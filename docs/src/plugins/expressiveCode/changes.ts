import type {
  AnnotationRenderOptions,
  ExpressiveCodeHookContext,
  ExpressiveCodePlugin,
} from "@expressive-code/core";
import { ExpressiveCodeAnnotation, definePlugin } from "astro-expressive-code";
import { addClassName, h, selectAll } from "astro-expressive-code/hast";
import type { Element, Parents } from "hast";

import { parseLines } from "../../util/codeLines.ts";

class RemovedLineAnnotation extends ExpressiveCodeAnnotation {
  render({ nodesToTransform }: AnnotationRenderOptions): Parents[] {
    for (const node of nodesToTransform)
      addClassName(node as Element, "removed");
    return nodesToTransform;
  }
}

class ChangedAnnotation extends ExpressiveCodeAnnotation {
  render({ nodesToTransform }: AnnotationRenderOptions): Parents[] {
    return nodesToTransform.map((node) =>
      h("strong", { class: "ec-changed" }, [node]),
    );
  }
}

/**
 * Shows how data changed, quieter than the green and red of the built-in markers `ins` and `del`:
 *
 * - `changed=/"Hamburg"/` emphasizes a new value,
 * - `removed={2}` strikes a line through. It is no longer part of the data, so it is neither copied nor part of the
 *   markdown version of the page (`src/plugins/remark/removedLines.ts`).
 */
export function changes(): ExpressiveCodePlugin {
  const removedLines = ({
    codeBlock,
  }: ExpressiveCodeHookContext): Set<number> =>
    parseLines(codeBlock.metaOptions.getRanges("removed").join(","));

  return definePlugin({
    name: "Changes",

    baseStyles: `
      .ec-changed {
        font-weight: 600;
        & span {
          color: var(--c-code-changed) !important; /* the rule of the theme is more specific */
        }
      }
      .ec-line.removed {
        user-select: none;
        & .code > :not(.indent) {
          color: var(--c-code-removed);
          text-decoration: line-through;
        }
        & .code span {
          color: inherit;
        }
      }
    `,

    hooks: {
      annotateCode(context): void {
        const { codeBlock } = context;
        const removed = removedLines(context);
        const changed = codeBlock.metaOptions.getRegExps("changed");
        codeBlock.getLines().forEach((line, index) => {
          if (removed.has(index + 1)) {
            line.addAnnotation(new RemovedLineAnnotation({}));
            return;
          }
          for (const pattern of changed) {
            for (const match of line.text.matchAll(pattern)) {
              line.addAnnotation(
                new ChangedAnnotation({
                  inlineRange: {
                    columnEnd: match.index + match[0].length,
                    columnStart: match.index,
                  },
                }),
              );
            }
          }
        });
      },

      postprocessRenderedBlock(context): void {
        const removed = removedLines(context);
        if (removed.size === 0) return;
        // the copy button holds the code in an attribute, with DEL characters as line breaks
        for (const button of selectAll(
          "button[data-code]",
          context.renderData.blockAst,
        )) {
          button.properties.dataCode = String(button.properties.dataCode)
            .split("\x7F")
            .filter((_line, index) => !removed.has(index + 1))
            .join("\x7F");
        }
      },
    },
  });
}
