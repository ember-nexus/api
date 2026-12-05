import type { RootContent } from "mdast";

import { formatJson } from "../../lib/exprPlayground.ts";

interface Props {
  example: {
    expression: string;
    parameters?: Record<string, unknown>;
    result?: unknown;
    error?: string;
  };
}

const label = (text: string): RootContent => ({
  type: "paragraph",
  children: [{ type: "strong", children: [{ type: "text", value: text }] }],
});

/**
 * Markdown port of `ExprExample.astro`: expression, variables and result as code blocks. The link to the playground
 * is left out, the playground needs the HTML page.
 */
export function ExprExample({ example }: Props): RootContent[] {
  const hasParameters =
    example.parameters !== undefined &&
    Object.keys(example.parameters).length > 0;
  const nodes: RootContent[] = [
    label("Expression:"),
    { type: "code", lang: "text", value: example.expression },
  ];
  if (hasParameters) {
    nodes.push(label("Variables:"), {
      type: "code",
      lang: "json",
      value: formatJson(example.parameters),
    });
  }
  if (example.error !== undefined) {
    nodes.push(label("Error:"), {
      type: "code",
      lang: "text",
      value: example.error,
    });
  } else {
    nodes.push(label("Result:"), {
      type: "code",
      lang: "json",
      value: formatJson(example.result),
    });
  }
  return nodes;
}
