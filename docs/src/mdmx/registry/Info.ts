import type { RootContent } from "mdast";

interface Props {
  title?: string;
  children: RootContent[];
}

/**
 * Like `Note`, but for hints which are informational and not warnings: rendered as a blockquote with a bold info
 * label, the closest CommonMark equivalent of the blue callout box.
 */
export function Info(props: Props): RootContent[] {
  const label: RootContent = {
    type: "paragraph",
    children: [
      {
        type: "strong",
        children: [{ type: "text", value: `ℹ ${props.title ?? "Info"}` }],
      },
    ],
  };
  return [{ type: "blockquote", children: [label, ...props.children] }];
}
