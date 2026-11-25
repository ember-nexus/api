import type { RootContent } from "mdast";

import {
  describeHolds,
  describeRequest,
  filterCells,
  isAllowed,
} from "../grantMatrix.ts";
import type { GrantMatrix as Matrix, Segment } from "../grantMatrix.ts";

interface Props {
  matrix: Matrix;
  types?: string[];
}

const phrasing = (segments: Segment[]): RootContent[] =>
  segments.map((segment) =>
    segment.code
      ? { type: "inlineCode", value: segment.text }
      : { type: "text", value: segment.text },
  );

/** Markdown port of `GrantMatrix.astro`: the same rows as a GFM table. */
export function GrantMatrix(props: Props): RootContent {
  const cell = (children: RootContent[]): RootContent => ({
    type: "tableCell",
    children,
  });
  const text = (value: string): RootContent[] => [{ type: "text", value }];
  const header: RootContent = {
    type: "tableRow",
    children: [
      cell(text("The giver holds")),
      cell(text("and hands out")),
      cell(text("Result")),
    ],
  };
  const rows: RootContent[] = filterCells(props.matrix, props.types).map(
    (row) => ({
      type: "tableRow",
      children: [
        cell(phrasing(describeHolds(row))),
        cell(phrasing(describeRequest(row))),
        cell(
          text(
            `${isAllowed(row) ? "✓" : "➖"} (${String(row.expectedStatus)})`,
          ),
        ),
      ],
    }),
  );
  return {
    type: "table",
    align: [null, null, null],
    children: [header, ...rows],
  } as RootContent;
}
