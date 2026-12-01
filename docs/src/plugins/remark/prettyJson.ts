import type { Code, Root } from "mdast";
import { visit } from "unist-util-visit";

/**
 * Code blocks with the language `json` are always pretty-printed (two spaces per level), where the content is valid
 * JSON. Content which is not valid JSON, e.g. with placeholders or comments, is left as it is.
 */
export function prettyJson() {
  return (tree: Root): void => {
    visit(tree, "code", (node: Code) => {
      if (node.lang !== "json") return;
      try {
        node.value = JSON.stringify(JSON.parse(node.value), null, 2);
      } catch {
        // not valid JSON, keep the author's text
      }
    });
  };
}
