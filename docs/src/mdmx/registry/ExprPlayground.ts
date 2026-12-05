import type { RootContent } from "mdast";

/**
 * Markdown port of `ExprPlayground.astro`. The playground runs Expr as WebAssembly in the browser and has no
 * CommonMark equivalent, so the markdown target only points to it.
 */
export function ExprPlayground(): RootContent {
  return {
    type: "paragraph",
    children: [
      {
        type: "emphasis",
        children: [
          {
            type: "text",
            value:
              "The interactive playground is available in the HTML version of this page.",
          },
        ],
      },
    ],
  };
}
