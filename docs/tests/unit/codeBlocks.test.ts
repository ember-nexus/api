import { ExpressiveCode, loadShikiTheme } from "astro-expressive-code";
import { selectAll, toHtml, toText } from "astro-expressive-code/hast";
import type { Root } from "hast";
import { expect, it } from "vitest";

import {
  changes,
  cypherGrammar,
  embeddedLanguages,
  exprGrammar,
} from "../../src/plugins/expressiveCode/index.ts";

const engine = new ExpressiveCode({
  defaultProps: { frame: "none" },
  plugins: [embeddedLanguages(), changes()],
  shiki: { langs: [cypherGrammar, exprGrammar] },
  themes: [await loadShikiTheme("min-dark"), await loadShikiTheme("min-light")],
});

const render = async (
  code: string,
  language: string,
  meta = "",
): Promise<Root> =>
  (await engine.render({ code, language, meta })).renderedGroupAst;

it("strikes removed lines through and does not copy them", async () => {
  const code = '{\n  "city": "Munich",\n  "city": "Hamburg"\n}';
  const ast = await render(code, "json", 'removed={2} changed=/"Hamburg"/');
  expect(selectAll(".removed", ast).map((n) => toText(n).trim())).toEqual([
    '"city": "Munich",',
  ]);
  expect(selectAll(".ec-changed", ast).map((n) => toText(n))).toEqual([
    '"Hamburg"',
  ]);
  expect(selectAll("button", ast)[0].properties.dataCode).toBe(
    '{\x7F  "city": "Hamburg"\x7F}',
  );
});

it("keeps the text and colors a query like Cypher of its own", async () => {
  const query = "MATCH path=((:Customer)) RETURN path";
  const color = (html: string): string =>
    /style="([^"]*)"[^>]*>MATCH/.exec(html)?.[1] ?? "none";
  const code = `{"type": "cypher-path-subset", "query": "${query}"}`;
  const ast = await render(code, "json");
  expect(toText(selectAll("pre code", ast)[0])).toBe(code);
  expect(color(toHtml(ast))).not.toBe("none");
  expect(color(toHtml(ast))).toBe(color(toHtml(await render(query, "cypher"))));
});
