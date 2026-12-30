import { globSync, readFileSync } from "node:fs";
import { resolve } from "node:path";

import { expect, it } from "vitest";

import {
  findEndpoints,
  findRequests,
  readEndpoints,
} from "../../../src/util/curlEndpoints.ts";

// The hover of a curl command links its endpoint. A new endpoint, or an unusual way to write an address, must not lose
// the link without notice.
const endpoints = readEndpoints();
const directory = resolve("src/data");
const requests = globSync("**/*.mdx", { cwd: directory }).flatMap((file) => {
  const source = readFileSync(resolve(directory, file), "utf8");
  return [...source.matchAll(/```(?:bash|sh|shell)\b[^\n]*\n([\s\S]*?)```/g)]
    .map(([, code]) => code)
    .flatMap((code) =>
      findRequests(code).map((request) => ({ ...request, code, file })),
    );
});

it("reads the endpoints", () => {
  expect(endpoints.length).toBeGreaterThan(50);
  for (const endpoint of endpoints) {
    expect(endpoint.endpoint).not.toBe("");
    expect(endpoint.method).toMatch(/^[A-Z]+$/);
    expect(endpoint.url).toMatch(/^\//);
  }
  expect(requests.length).toBeGreaterThan(20);
});

it("knows the endpoint of every curl command", () => {
  const unknown = requests
    .filter(
      ({ code, start }) =>
        !findEndpoints(code, endpoints).some((found) => found.start === start),
    )
    .map(({ file, method, path }) => `${file}: ${method} ${path}`);
  expect(unknown).toEqual([]);
});
