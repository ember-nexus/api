import { describe, expect, it } from "vitest";

import { parseLines } from "../../src/util/codeLines.ts";
import { findEmbeddedCode } from "../../src/util/embeddedCode.ts";

const find = (value: unknown): string[][] =>
  findEmbeddedCode(JSON.stringify(value, null, 2), "json").map(
    ({ code, language }) => [language, code],
  );

describe("findEmbeddedCode", () => {
  it("finds the query of a Cypher step by its type", () => {
    const query = "MATCH path=((:A)) RETURN path";
    expect(find({ steps: [{ query, type: "cypher-path-subset" }] })).toEqual([
      ["cypher", query],
    ]);
    expect(find({ query, type: "other", x: "cypher-path-subset" })).toEqual([]);
    expect(find({ description: query, type: "cypher-path-subset" })).toEqual(
      [],
    );
  });

  it("finds Expr in double curly brackets, but not in Cypher", () => {
    expect(find({ a: ["x {{ now() }} y {{b}}"] })).toEqual([
      ["expr", " now() "],
      ["expr", "b"],
    ]);
    expect(find({ query: "{{a}}", type: "cypher-path-subset" })).toEqual([
      ["cypher", "{{a}}"],
    ]);
  });

  it("finds rules by their keys", () => {
    expect(find({ rule: "a == 1" })).toEqual([["expr", "a == 1"]]);
    expect(find({ expression: "a", name: "n" })).toEqual([["expr", "a"]]);
    expect(find({ expression: "a" })).toEqual([]);
  });

  it("maps escaped characters to their place in the source", () => {
    const source = String.raw`{"rule": "a == \"b\" && c"}`;
    const [{ code, offsets }] = findEmbeddedCode(source, "json");
    expect(code).toBe('a == "b" && c');
    expect(offsets).toHaveLength(code.length + 1);
    expect(source.slice(offsets[code.indexOf("&")])).toBe('&& c"}');
  });

  it("reads the JSON of a shell command, and nothing else", () => {
    const source = `curl -d '{
        "rule": "a"
      }' $EMBER_NEXUS | jq '.rule'`;
    const [{ offsets }, ...rest] = findEmbeddedCode(source, "bash");
    expect(source[offsets[0]]).toBe("a");
    expect(rest).toEqual([]);
    expect(findEmbeddedCode(source, "yaml")).toEqual([]);
  });

  it("survives broken and shortened JSON", () => {
    expect(() => findEmbeddedCode('{ "rule": "a \\', "json")).not.toThrow();
    expect(
      findEmbeddedCode('{ "rule": "a", // …\n  ... }', "json"),
    ).toHaveLength(1);
  });
});

describe("parseLines", () => {
  it("reads numbers and ranges", () => {
    expect([...parseLines("2, 4-6")]).toEqual([2, 4, 5, 6]);
    expect([...parseLines("")]).toEqual([]);
  });
});
