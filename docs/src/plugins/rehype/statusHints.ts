import type { Element, Root } from "hast";
import { visit } from "unist-util-visit";

import { parseStatus } from "../../util/httpStatus.ts";

/** Explains status codes in the text, e.g. `404 Not Found`, on hover (`src/component/hints.ts`). */
export function statusHints() {
  return (tree: Root): void => {
    visit(tree, "element", (node: Element, _index, parent) => {
      if (node.tagName !== "code") return;
      // code blocks have their own plugin, and a link already leads to an explanation
      if (parent?.type === "element" && ["a", "pre"].includes(parent.tagName))
        return;
      const [child] = node.children;
      if (node.children.length !== 1 || child.type !== "text") return;
      const hint = parseStatus(child.value);
      if (hint) node.properties.dataHint = JSON.stringify(hint);
    });
  };
}
