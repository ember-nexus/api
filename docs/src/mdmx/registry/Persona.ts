// Markdown counterpart of `Persona.astro`.
import type { Paragraph, PhrasingContent } from "mdast";

export function Persona(props: { who: string; children?: unknown }): Paragraph {
  const children = [props.children ?? []].flat() as PhrasingContent[];
  return {
    type: "paragraph",
    children: [
      { type: "strong", children: [{ type: "text", value: props.who }] },
      { type: "text", value: " " },
      ...children,
    ],
  };
}
