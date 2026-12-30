// Highlighting in the Expr playground, with the grammars and themes of the code blocks.
import { createHighlighterCore } from "shiki/core";
import { createJavaScriptRegexEngine } from "shiki/engine/javascript";
import json from "shiki/langs/json.mjs";
import minDark from "shiki/themes/min-dark.mjs";
import minLight from "shiki/themes/min-light.mjs";

import { exprGrammar } from "../plugins/expressiveCode/exprGrammar.ts";

export type Language = "expr" | "json";

/** Longer text, e.g. a loaded file, is shown in one color, coloring it would block typing. */
const MAX_LENGTH = 50_000;

export interface Highlighter {
  /** Writes the colored code into the element, its CSS picks `--light` or `--dark` of every span. */
  paint(target: HTMLElement, code: string, language: Language): void;
  /**
   * A textarea can not color its own text, so a mirror behind it shows the colored copy and the text of the field turns
   * transparent. Call the result after setting the value of the field in a script.
   */
  field(
    field: HTMLTextAreaElement,
    mirror: HTMLElement,
    language: Language,
  ): () => void;
}

export async function createPlaygroundHighlighter(): Promise<Highlighter> {
  const highlighter = await createHighlighterCore({
    engine: createJavaScriptRegexEngine(),
    langs: [exprGrammar, json],
    themes: [minLight, minDark],
  });

  const paint: Highlighter["paint"] = (target, code, language) => {
    if (code.length > MAX_LENGTH) {
      target.textContent = code;
      return;
    }
    const lines = highlighter.codeToTokensWithThemes(code, {
      lang: language,
      themes: { light: "min-light", dark: "min-dark" },
    });
    target.replaceChildren(
      ...lines.flatMap((line, index) => [
        ...(index > 0 ? ["\n"] : []),
        ...line.map((token) => {
          const span = document.createElement("span");
          span.textContent = token.content;
          span.style.setProperty("--light", token.variants.light.color ?? null);
          span.style.setProperty("--dark", token.variants.dark.color ?? null);
          return span;
        }),
      ]),
    );
  };

  const field: Highlighter["field"] = (textarea, mirror, language) => {
    const sync = (): void => {
      mirror.scrollTop = textarea.scrollTop;
    };
    const render = (): void => {
      paint(mirror, textarea.value, language);
      // the last line of a textarea has a height even while it is empty
      mirror.append("\u200b");
      sync();
    };
    textarea.addEventListener("input", render);
    textarea.addEventListener("scroll", sync);
    textarea.dataset.highlighted = "";
    render();
    return render;
  };

  return { paint, field };
}
