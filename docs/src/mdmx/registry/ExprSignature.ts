import type { RootContent } from "mdast";

import { exprFunctionContexts } from "../../lib/exprInventory.ts";

interface Props {
  name: string;
  signature: string;
}

/** Markdown port of `ExprSignature.astro`. */
export function ExprSignature(props: Props): RootContent {
  return {
    type: "paragraph",
    children: [
      { type: "inlineCode", value: props.signature },
      { type: "text", value: ` - ${exprFunctionContexts(props.name)}` },
    ],
  };
}
