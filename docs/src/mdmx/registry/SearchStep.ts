// Markdown counterpart of `SearchStep.astro`.
import type { PhrasingContent } from "mdast";

export function SearchStep(props: {
  label: string;
  children?: unknown;
}): PhrasingContent[] {
  const children = [props.children ?? []].flat() as PhrasingContent[];
  return [
    { type: "inlineCode", value: props.label },
    { type: "text", value: " " },
    ...children,
  ];
}
