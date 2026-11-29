import type { RootContent } from "mdast";

/**
 * Markdown port of `ElementIdTool.astro`. The generator / reader needs JavaScript and has no
 * CommonMark equivalent, so the markdown target only points to it.
 */
export function ElementIdTool(): RootContent {
  return {
    type: "paragraph",
    children: [
      {
        type: "emphasis",
        children: [
          {
            type: "text",
            value:
              "An interactive element id generator and reader is available in the HTML version of this page.",
          },
        ],
      },
    ],
  };
}
