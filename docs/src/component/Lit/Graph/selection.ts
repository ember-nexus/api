/**
 * The node which is selected on the page. A click on a node outlines it in all graphs, and where its id, or a shell
 * variable with its id, is part of the code.
 *
 * Nodes of different graphs are the same if they have the same id of the API, or otherwise the same type and name.
 */
const ELEMENT_ID = /^[0-9A-Za-z]{37}$/;
const CODE = "main code";

export interface SelectableNode {
  id: string;
  name?: string;
  /** Another value which stands for the node in the code, e.g. a token. */
  ref?: string;
  type?: string;
}

type Listener = () => void;

let graphs = 0;

export function selectionKey(node: SelectableNode, graph: number): string {
  if (ELEMENT_ID.test(node.id)) return node.id;
  return node.name ? `${node.type ?? ""}|${node.name}` : `${graph}|${node.id}`;
}

class Selection {
  private listeners = new Set<Listener>();
  /** Values in the code, e.g. ids, and the keys of their nodes. */
  private values = new Map<string, string>();
  private marked = new Set<string>();
  private timer = 0;
  private isListening = false;
  key: string | null = null;

  /** Registers the nodes of a graph, and returns a number which tells the graph from others. */
  register(nodes: SelectableNode[], listener: Listener): number {
    const graph = ++graphs;
    for (const node of nodes)
      for (const value of [node.id, node.ref])
        if (value && (ELEMENT_ID.test(value) || value === node.ref))
          this.values.set(value, selectionKey(node, graph));
    this.listeners.add(listener);
    if (!this.isListening) {
      this.isListening = true;
      document.addEventListener("click", this.onClick);
      document.addEventListener("keydown", this.onKeyDown);
    }
    // all graphs of the page are registered at about the same time
    clearTimeout(this.timer);
    this.timer = window.setTimeout(() => this.markCode(), 50);
    return graph;
  }

  unregister(listener: Listener): void {
    this.listeners.delete(listener);
  }

  toggle(key: string | null): void {
    this.key = key === this.key ? null : key;
    for (const node of document.querySelectorAll<HTMLElement>("[data-node]"))
      node.toggleAttribute("data-selected", node.dataset.node === this.key);
    for (const listener of this.listeners) listener();
  }

  private onClick = (event: MouseEvent): void => {
    const target = event.target;
    if (!(target instanceof Element) || !getSelection()?.isCollapsed) return;
    const node = target.closest<HTMLElement>("[data-node]");
    if (node && !target.closest("a")) this.toggle(node.dataset.node!);
  };

  private onKeyDown = (event: KeyboardEvent): void => {
    if (event.key === "Escape" && this.key && !document.fullscreenElement)
      this.toggle(null);
  };

  /** Finds the nodes in the code of the page. */
  private markCode(): void {
    const blocks = [...document.querySelectorAll<HTMLElement>(CODE)];
    const keys = new Map(this.values);
    // `ACME=02Ii…`: the variable stands for the node as well
    for (const block of blocks)
      for (const line of block.querySelectorAll(".ec-line")) {
        const [, name, value] =
          /^\s*(?:export )?(\w+)=["']?([^\s"']+)["']?\s*$/.exec(
            line.textContent,
          ) ?? [];
        const key = this.values.get(value);
        if (!key) continue;
        keys.set(`$${name}`, key);
        keys.set(`\${${name}}`, key);
        keys.set(`${name}=`, key);
      }
    const known = [...keys].filter(([value]) => !this.marked.has(value));
    if (known.length === 0) return;
    for (const [value] of known) this.marked.add(value);

    const values = known
      .map(([value]) => value.replace(/[.*+?^${}()|[\]\\]/g, "\\$&"))
      .map((value) =>
        value.endsWith("=")
          ? `^${value.slice(0, -1)}(?==|$)`
          : `${value}(?!\\w)`,
      );
    const pattern = new RegExp(values.join("|"), "g");
    for (const block of blocks) {
      const walker = document.createTreeWalker(block, NodeFilter.SHOW_TEXT);
      const texts: Text[] = [];
      while (walker.nextNode()) texts.push(walker.currentNode as Text);
      for (const text of texts)
        for (const match of [...text.data.matchAll(pattern)].reverse()) {
          const key = keys.get(match[0]) ?? keys.get(`${match[0]}=`);
          // `ACME` is only the variable at the start of an assignment
          if (!key) continue;
          if (
            !keys.has(match[0]) &&
            !text.parentElement
              ?.closest(".ec-line")
              ?.textContent.includes(`${match[0]}=`)
          )
            continue;
          const part = text.splitText(match.index);
          part.splitText(match[0].length);
          const node = document.createElement("span");
          node.dataset.node = key;
          node.toggleAttribute("data-selected", key === this.key);
          part.replaceWith(node);
          node.append(part);
        }
    }
  }
}

export const selection = new Selection();
