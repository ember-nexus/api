import { describe, it, expect } from "vitest";
import { appendIconWithoutLineBreak } from "../../src/plugins/rehype/linkAugmentation";

const icon = { type: "element", tagName: "svg", properties: {}, children: [] };
const text = (value: string) => ({ type: "text", value });

// eslint-disable-next-line @typescript-eslint/no-explicit-any
const wrapOf = (nodes: any[]) => nodes[nodes.length - 1];

describe("appendIconWithoutLineBreak", () => {
  it("keeps the last word of the link text and the icon together", () => {
    const result = appendIconWithoutLineBreak([text("the schema reference ")], icon);

    expect(result[0]).toEqual(text("the schema "));
    expect(wrapOf(result).properties.className).toEqual(["link-icon-wrap"]);
    expect(wrapOf(result).children).toEqual([text("reference"), icon]);
  });

  it("wraps a single word completely", () => {
    const result = appendIconWithoutLineBreak([text("schemas")], icon);

    expect(result).toHaveLength(1);
    expect(wrapOf(result).children).toEqual([text("schemas"), icon]);
  });

  it("keeps a short trailing inline element together with the icon", () => {
    const code = { type: "element", tagName: "code", properties: {}, children: [text("GET /schema")] };
    const result = appendIconWithoutLineBreak([text("see "), code], icon);

    expect(result[0]).toEqual(text("see "));
    expect(wrapOf(result).children).toEqual([code, icon]);
  });

  it("joins a long trailing inline element and the icon with a word joiner", () => {
    const code = { type: "element", tagName: "code", properties: {}, children: [text("x".repeat(60))] };
    const result = appendIconWithoutLineBreak([code], icon);

    expect(result[0]).toBe(code);
    expect(wrapOf(result).children).toEqual([text("⁠"), icon]);
  });

  it("handles links without text", () => {
    const result = appendIconWithoutLineBreak([], icon);

    expect(result).toHaveLength(1);
    expect(wrapOf(result).children).toEqual([icon]);
  });
});
