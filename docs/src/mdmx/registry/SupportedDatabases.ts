import type { RootContent } from "mdast";

import { selectCategories } from "../../component/supportedDatabases.ts";
import type {
  CategoryId,
  Database,
} from "../../component/supportedDatabases.ts";

/** Markdown port of `SupportedDatabases.astro`: a GFM table, without the logos. */
export function SupportedDatabases(props: {
  category?: CategoryId;
}): RootContent {
  const cell = (children: RootContent[]): RootContent => ({
    type: "tableCell",
    children,
  });
  const text = (value: string): RootContent => ({ type: "text", value });
  const databases = (list: Database[]): RootContent[] =>
    list.length === 0
      ? [text("none")]
      : list.flatMap((database, index): RootContent[] => [
          ...(index > 0 ? [text(", ")] : []),
          {
            type: "link",
            url: database.url,
            children: [text(database.name)],
          } as RootContent,
          text(` (${database.license}${database.planned ? ", planned" : ""})`),
        ]);
  const row = (cells: RootContent[][]): RootContent => ({
    type: "tableRow",
    children: cells.map(cell),
  });

  return {
    type: "table",
    align: [null, null, null],
    children: [
      row([[text("Purpose")], [text("Default")], [text("Alternatives")]]),
      ...selectCategories(props.category).map(
        ({ purpose, primary, alternatives }) =>
          row([[text(purpose)], databases([primary]), databases(alternatives)]),
      ),
    ],
  } as RootContent;
}
