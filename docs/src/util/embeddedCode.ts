import { type Node, parseTree } from "jsonc-parser";

export type EmbeddedLanguage = "cypher" | "expr";

/** Code in a JSON string. `start` and `end` are the places in the JSON, for every character of `code`. */
export interface EmbeddedCode {
  code: string;
  language: EmbeddedLanguage;
  /** `offsets[i]` is where the i-th character of `code` starts in the source, the last entry is its end. */
  offsets: number[];
}

/** Characters of a JSON string with their places in the source; escapes like `\"` are one character. */
function decode(
  source: string,
  node: Node,
): { offsets: number[]; text: string } {
  const offsets: number[] = [];
  let text = "";
  const end = node.offset + node.length - 1;
  for (let i = node.offset + 1; i < end;) {
    const length = source[i] !== "\\" ? 1 : source[i + 1] === "u" ? 6 : 2;
    offsets.push(i);
    text += JSON.parse(`"${source.slice(i, i + length)}"`) as string;
    i += length;
  }
  offsets.push(end);
  return { offsets, text };
}

/** The `{{ … }}` of a string. */
function* templates(source: string, node: Node): Generator<EmbeddedCode> {
  if (!String(node.value).includes("{{")) return;
  const { offsets, text } = decode(source, node);
  for (const match of text.matchAll(/\{\{([\s\S]*?)\}\}/g)) {
    const start = match.index + 2;
    const end = start + match[1].length;
    yield {
      code: match[1],
      language: "expr",
      offsets: offsets.slice(start, end + 1),
    };
  }
}

function whole(
  source: string,
  node: Node,
  language: EmbeddedLanguage,
): EmbeddedCode {
  const { offsets, text } = decode(source, node);
  return { code: text, language, offsets };
}

function* search(source: string, node: Node): Generator<EmbeddedCode> {
  if (node.type === "string") {
    yield* templates(source, node);
    return;
  }
  if (node.type !== "object") {
    for (const child of node.children ?? []) yield* search(source, child);
    return;
  }

  const properties = new Map<string, Node>();
  for (const { children } of node.children ?? [])
    if (children?.length === 2)
      properties.set(String(children[0].value), children[1]);
  const isString = (key: string): boolean =>
    properties.get(key)?.type === "string";
  // a search step: Cypher has no `{{ }}`, so nothing else of it is searched
  const isCypher =
    properties.get("type")?.value === "cypher-path-subset" && isString("query");

  for (const [key, value] of properties) {
    if (isCypher && key === "query") yield whole(source, value, "cypher");
    // rules of schemas (`name` and `expression`), and of workers and renditions (`rule`)
    else if (
      value.type === "string" &&
      (key === "rule" || (key === "expression" && isString("name")))
    )
      yield whole(source, value, "expr");
    else yield* search(source, value);
  }
}

/**
 * Finds Cypher and Expr in JSON, and in the JSON which a shell command sends (`-d '{ … }'`). What a string contains is
 * decided by its place in the JSON, never by how it looks: a description which mentions `MATCH` stays a text.
 */
export function findEmbeddedCode(
  source: string,
  language: string,
): EmbeddedCode[] {
  if (!/cypher-path-subset|\{\{|"rule"|"expression"/.test(source)) return [];
  const starts =
    language === "json"
      ? [0]
      : ["bash", "sh", "shell"].includes(language)
        ? [...source.matchAll(/'(?=\s*[{[])/g)].map(({ index }) => index + 1)
        : [];
  return starts.flatMap((start) => {
    // blanks instead of what is before, so that all places are the ones of the source
    const text = " ".repeat(start) + source.slice(start);
    const root = parseTree(text);
    return root ? [...search(text, root)] : [];
  });
}
