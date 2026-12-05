import type { PhrasingContent, RootContent, TableCell, TableRow } from "mdast";

import { exprInventory, exprOperatorGroups } from "../../lib/exprInventory.ts";

const cell = (children: PhrasingContent[]): TableCell => ({
  type: "tableCell",
  children,
});
const text = (value: string): PhrasingContent => ({ type: "text", value });

/** Markdown port of `ExprOperatorList.astro`. */
export function ExprOperatorList(): RootContent {
  const rows: TableRow[] = [
    ...exprOperatorGroups(exprInventory.operators.binary).map((ops) => ({
      kind: "binary",
      ops,
    })),
    ...exprOperatorGroups(exprInventory.operators.unary).map((ops) => ({
      kind: "unary",
      ops,
    })),
  ].map(({ kind, ops }) => ({
    type: "tableRow",
    children: [
      cell([text(kind)]),
      cell([text(String(ops[0].precedence))]),
      cell(
        ops.flatMap((op, i): PhrasingContent[] => [
          ...(i > 0 ? [text(" ")] : []),
          { type: "inlineCode", value: op.operator },
        ]),
      ),
      cell([text(ops[0].associativity)]),
    ],
  }));
  return {
    type: "table",
    align: [null, null, null, null],
    children: [
      {
        type: "tableRow",
        children: ["Kind", "Precedence", "Operators", "Associativity"].map(
          (h) => cell([text(h)]),
        ),
      },
      ...rows,
    ],
  };
}
