import { describe, expect, it } from "vitest";

import { findEndpoints } from "../../src/util/curlEndpoints.ts";
import { parseStatus } from "../../src/util/httpStatus.ts";
import { formatCypher, formatExpr } from "../../src/util/prettyCode.ts";

describe("formatCypher", () => {
  it("starts a line for every clause", () => {
    expect(
      formatCypher(
        'MATCH path=((a:With)) WHERE a.name STARTS WITH "x WHERE y" RETURN path ORDER BY a.limit LIMIT 5',
      ),
    ).toBe(
      'MATCH path=((a:With))\nWHERE a.name STARTS WITH "x WHERE y"\nRETURN path\nORDER BY a.limit\nLIMIT 5',
    );
  });
});

describe("formatExpr", () => {
  it("keeps short code in one line", () => {
    expect(formatExpr("a ? b : c")).toBe("a ? b : c");
  });

  it("splits conditions, operators and arguments", () => {
    expect(
      formatExpr(
        'document.year == nil || document.year > 0 ? true : "The year: is it ? positive"',
      ),
    ).toBe(
      'document.year == nil || document.year > 0\n  ? true\n  : "The year: is it ? positive"',
    );
    expect(
      formatExpr(
        "map(sortBy(filter(elements, #.score > 1.0), .score), {id: #.id, s: #.score})",
      ),
    ).toBe(
      "map(\n  sortBy(filter(elements, #.score > 1.0), .score),\n  {id: #.id, s: #.score}\n)",
    );
  });

  it("does not touch broken code", () => {
    expect(formatExpr("map(a, b")).toBe("map(a, b");
  });
});

describe("findEndpoints", () => {
  const endpoints = [
    ["get-element", "GET", "/<uuid>"],
    ["patch-element", "PATCH", "/<uuid>"],
    ["post-search", "POST", "/search"],
    ["post-element", "POST", "/<uuid>"],
    ["get-webdav", "GET", "/webdav/<path>"],
  ].map(([endpoint, method, url]) => ({ endpoint, method, name: "", url }));
  const find = (code: string): string[] =>
    findEndpoints(code, endpoints).map(
      ({ end, endpoint, start }) =>
        `${endpoint.endpoint} ${code.slice(start, end)}`,
    );

  it("reads method and path", () => {
    expect(
      find("curl -X PATCH \\\n  -d '{}' \\\n  $EMBER_NEXUS/$ACME"),
    ).toEqual(["patch-element $EMBER_NEXUS/$ACME"]);
    expect(find("curl -d '{}' \"$EMBER_NEXUS/search?a=1\" | jq")).toEqual([
      "post-search $EMBER_NEXUS/search?a=1",
    ]);
    expect(find("curl https://api.example.com/webdav/a/b.txt")).toEqual([
      "get-webdav https://api.example.com/webdav/a/b.txt",
    ]);
  });

  it("reads commands in scripts", () => {
    expect(find('job=$(curl -sS -H "$token" "$API/$id")')).toEqual([
      "get-element $API/$id",
    ]);
    expect(find("id=$(curl -sS $EMBER_NEXUS/$ID)")).toEqual([
      "get-element $EMBER_NEXUS/$ID",
    ]);
  });

  it("ignores other addresses", () => {
    expect(find("curl https://example.org/search")).toEqual([]);
    expect(find("curl $EMBER_NEXUS/unknown")).toEqual([]);
    expect(find("EMBER_NEXUS=https://api.example.com")).toEqual([]);
  });
});

describe("parseStatus", () => {
  it("reads codes with and without their name", () => {
    expect(parseStatus("404")?.name).toBe("Not Found");
    expect(parseStatus("404 Not found")?.status).toBe(404);
    expect(parseStatus("200 elements")).toBeNull();
    expect(parseStatus("299")).toBeNull();
  });
});
