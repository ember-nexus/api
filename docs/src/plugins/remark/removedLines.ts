import type { Root } from "mdast";
import { visit } from "unist-util-visit";

import { parseLines } from "../../util/codeLines.ts";

/**
 * For the markdown version of a page: drops the lines which the HTML version shows struck through (`removed={2}`, see
 * `src/plugins/expressiveCode/changes.ts`), as plain text could not tell that they are gone.
 */
export function removedLines(): (tree: Root) => void {
  return (tree) => {
    visit(tree, "code", (node) => {
      const range = /\bremoved=\{([^}]*)\}/.exec(node.meta ?? "");
      if (!range) return;
      const removed = parseLines(range[1]);
      node.value = node.value
        .split("\n")
        .filter((_line, index) => !removed.has(index + 1))
        .join("\n");
    });
  };
}
