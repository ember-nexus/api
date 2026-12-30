import type {
  AnnotationBaseOptions,
  AnnotationRenderOptions,
  ExpressiveCodePlugin,
} from "@expressive-code/core";
import { ExpressiveCodeAnnotation, definePlugin } from "astro-expressive-code";
import { h } from "astro-expressive-code/hast";
import type { Element, ElementContent, Parents } from "hast";

import {
  type Endpoint,
  findEndpoints,
  readEndpoints,
} from "../../util/curlEndpoints.ts";
import type { Hint } from "../../util/hints.ts";
import { statusHint } from "../../util/httpStatus.ts";

/** Adds a hint to a part of a line, see `src/util/hints.ts`. */
export class HintAnnotation extends ExpressiveCodeAnnotation {
  private readonly hint: Hint;

  constructor({ hint, ...rest }: { hint: Hint } & AnnotationBaseOptions) {
    super({ ...rest, renderPhase: "latest" });
    this.hint = hint;
  }

  render({ nodesToTransform }: AnnotationRenderOptions): Parents[] {
    return nodesToTransform.map((node) =>
      h("span", { "data-hint": JSON.stringify(this.hint) }, [node]),
    );
  }
}

/** The renderer wraps every color on its own; a hint is one part. */
function joinHints(node: Parents): void {
  const children: ElementContent[] = [];
  for (const child of node.children as ElementContent[]) {
    const previous = children.at(-1);
    const hint = (child as Element).properties?.dataHint;
    if (
      hint &&
      (previous as Element | undefined)?.properties?.dataHint === hint
    )
      (previous as Element).children.push(...(child as Element).children);
    else children.push(child);
  }
  node.children = children;
  for (const child of children) if (child.type === "element") joinHints(child);
}

let endpoints: Endpoint[] | null = null;

/** Explains status codes in HTTP responses, and links the addresses in `curl` commands to their endpoints. */
export function hints(): ExpressiveCodePlugin {
  return definePlugin({
    name: "Hints",
    hooks: {
      annotateCode({ codeBlock }): void {
        if (codeBlock.language === "http") {
          for (const line of codeBlock.getLines()) {
            const match = /^HTTP\/[\d.]+ (\d{3}\b.*?)\s*$/.exec(line.text);
            const hint = match ? statusHint(parseInt(match[1])) : null;
            if (match && hint)
              line.addAnnotation(
                new HintAnnotation({
                  hint,
                  inlineRange: {
                    columnEnd: line.text.trimEnd().length,
                    columnStart: line.text.indexOf(match[1], 5),
                  },
                }),
              );
          }
        }

        if (["bash", "sh", "shell"].includes(codeBlock.language)) {
          let offset = 0;
          const found = findEndpoints(
            codeBlock.code,
            (endpoints ??= readEndpoints()),
          );
          for (const line of codeBlock.getLines()) {
            for (const { end, endpoint, start } of found) {
              if (start < offset || start >= offset + line.text.length)
                continue;
              line.addAnnotation(
                new HintAnnotation({
                  hint: {
                    href: `/api/${endpoint.endpoint}`,
                    method: endpoint.method,
                    name: endpoint.name,
                    type: "endpoint",
                    url: endpoint.url,
                  },
                  inlineRange: {
                    columnEnd: end - offset,
                    columnStart: start - offset,
                  },
                }),
              );
            }
            offset += line.text.length + 1;
          }
        }
      },

      postprocessRenderedLine({ renderData }): void {
        joinHints(renderData.lineAst);
      },
    },
  });
}
