import type {
  AnnotationRenderOptions,
  ExpressiveCodeLine,
  ExpressiveCodePlugin,
} from "@expressive-code/core";
import {
  ExpressiveCodeAnnotation,
  InlineStyleAnnotation,
  definePlugin,
} from "astro-expressive-code";
import { h, toHtml } from "astro-expressive-code/hast";
import type { Parents } from "hast";
import {
  type Highlighter,
  type ThemeRegistration,
  createHighlighter,
} from "shiki";

import { cypherGrammar } from "./cypherGrammar.ts";
import { exprGrammar } from "./exprGrammar.ts";
import { HintAnnotation } from "./hints.ts";
import {
  type EmbeddedLanguage,
  findEmbeddedCode,
} from "../../util/embeddedCode.ts";
import { formatCypher, formatExpr } from "../../util/prettyCode.ts";

let highlighter: Promise<Highlighter> | null = null;

function getHighlighter(): Promise<Highlighter> {
  highlighter ??= createHighlighter({
    langs: [cypherGrammar, exprGrammar],
    themes: [],
  });
  return highlighter;
}

class EmbeddedAnnotation extends ExpressiveCodeAnnotation {
  render({ nodesToTransform }: AnnotationRenderOptions): Parents[] {
    return nodesToTransform.map((node) =>
      h("span", { class: "ec-embedded" }, [node]),
    );
  }
}

/** Removes the color of a range, i.e. the one color of the JSON string around it. */
function clearColor(
  line: ExpressiveCodeLine,
  start: number,
  end: number,
): void {
  for (const annotation of [...line.getAnnotations()]) {
    const range = annotation.inlineRange;
    if (!(annotation instanceof InlineStyleAnnotation) || !range) continue;
    if (range.columnEnd <= start || range.columnStart >= end) continue;
    line.deleteAnnotation(annotation);
    for (const [columnStart, columnEnd] of [
      [range.columnStart, Math.min(range.columnEnd, start)],
      [Math.max(range.columnStart, end), range.columnEnd],
    ])
      if (columnStart < columnEnd)
        line.addAnnotation(
          new InlineStyleAnnotation({
            ...annotation,
            inlineRange: { columnEnd, columnStart },
          }),
        );
  }
}

const LABELS: Record<EmbeddedLanguage, string> = {
  cypher: "Cypher",
  expr: "Expr",
};
/** Shorter code is easy to read as it is. */
const MIN_HINT_LENGTH = 40;

/** Highlights code in the markup of Expressive Code, whose styles hold the colors of all themes. */
function highlight(
  shiki: Highlighter,
  code: string,
  language: EmbeddedLanguage,
  themes: string[],
): string {
  const { tokens } = shiki.codeToTokens(code, {
    cssVariablePrefix: "--",
    defaultColor: false,
    lang: language,
    themes: Object.fromEntries(themes.map((name, index) => [index, name])),
  });
  return tokens
    .map((line) => {
      const spans = line.map(({ content, htmlStyle }) =>
        h(
          "span",
          {
            style: Object.entries(htmlStyle ?? {})
              .filter(([name]) => /^--\d+$/.test(name))
              .map(([name, color]) => `${name}:${color}`)
              .join(";"),
          },
          content,
        ),
      );
      return toHtml(
        h("div", { class: "ec-line" }, [h("div", { class: "code" }, spans)]),
      );
    })
    .join("");
}

interface Options {
  /** Marks the embedded code with a faint background. */
  background?: boolean;
  /** Only colors keywords and functions, everything else keeps the color of the string. */
  quiet?: boolean;
}

/**
 * Highlights Cypher and Expr in the strings of JSON, see `findEmbeddedCode`. Longer code has a hint which shows it in
 * lines and without the escapes of JSON.
 */
export function embeddedLanguages({
  background = false,
  quiet = false,
}: Options = {}): ExpressiveCodePlugin {
  return definePlugin({
    name: "Embedded Languages",

    baseStyles: `
      .ec-embedded {
        background: var(--c-code-embedded-bg);
        border-radius: 0.2em;
        padding-block: 0.15em;
        box-decoration-break: clone;
      }
    `,

    hooks: {
      async annotateCode({ codeBlock, styleVariants }): Promise<void> {
        const found = findEmbeddedCode(codeBlock.code, codeBlock.language);
        if (found.length === 0) return;
        const shiki = await getHighlighter();

        const lines = codeBlock.getLines();
        const lineStarts: number[] = [];
        let offset = 0;
        for (const line of lines) {
          lineStarts.push(offset);
          offset += line.text.length + 1;
        }

        for (const { code, language, offsets } of found) {
          // a JSON string is always in one line
          const lineIndex = lineStarts.findLastIndex(
            (start) => start <= offsets[0],
          );
          const line = lines[lineIndex];
          const column = (index: number): number =>
            offsets[index] - lineStarts[lineIndex];
          if (background)
            line.addAnnotation(
              new EmbeddedAnnotation({
                inlineRange: {
                  columnEnd: column(code.length),
                  columnStart: column(0),
                },
                renderPhase: "later",
              }),
            );
          if (!quiet) clearColor(line, column(0), column(code.length));

          const formatted = (language === "cypher" ? formatCypher : formatExpr)(
            code,
          );
          const isEscaped = offsets.at(-1)! - offsets[0] !== code.length;
          const needsHint =
            code.length >= MIN_HINT_LENGTH &&
            (isEscaped || formatted.includes("\n"));

          const themeNames: string[] = [];
          for (const [
            styleVariantIndex,
            { theme },
          ] of styleVariants.entries()) {
            const name = `embedded-${theme.name}`;
            themeNames.push(name);
            if (!shiki.getLoadedThemes().includes(name))
              await shiki.loadTheme({
                bg: theme.bg,
                fg: theme.fg,
                name,
                settings: theme.settings as ThemeRegistration["settings"],
                type: theme.type,
              });
            const { tokens } = shiki.codeToTokens(code, {
              includeExplanation: "scopeName",
              lang: language,
              theme: name,
            });
            for (const token of tokens.flat()) {
              const scopes = (token.explanation ?? [])
                .flatMap(({ scopes }) =>
                  scopes.map(({ scopeName }) => scopeName),
                )
                .join(" ");
              if (
                quiet &&
                !/keyword\.(control|operator\.word)|support\.function/.test(
                  scopes,
                )
              )
                continue;
              const range = {
                columnEnd: column(token.offset + token.content.length),
                columnStart: column(token.offset),
              };
              if (quiet && styleVariantIndex === 0)
                clearColor(line, range.columnStart, range.columnEnd);
              line.addAnnotation(
                new InlineStyleAnnotation({
                  color: token.color,
                  inlineRange: range,
                  renderPhase: "earliest",
                  styleVariantIndex,
                }),
              );
            }
          }

          if (needsHint)
            line.addAnnotation(
              new HintAnnotation({
                hint: {
                  code: formatted,
                  html: highlight(shiki, formatted, language, themeNames),
                  label: LABELS[language],
                  type: "code",
                },
                inlineRange: {
                  columnEnd: column(code.length),
                  columnStart: column(0),
                },
              }),
            );
        }
      },
    },
  });
}
