// Markdown counterpart of `UseCaseLabel.astro`: the text of the label.
import type { Strong } from "mdast";

import { type UseCase, useCases } from "../../component/useCases.ts";

export function UseCaseLabel(props: { name: UseCase }): Strong {
  return {
    type: "strong",
    children: [{ type: "text", value: useCases[props.name].text }],
  };
}
