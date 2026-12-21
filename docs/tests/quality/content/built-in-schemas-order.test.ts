import { existsSync, readFileSync, readdirSync } from "fs";
import { join } from "path";

import { describe, expect, it } from "vitest";

// The sidebar lists the pages of the built-in schemas by their file name. Node types come first, relation types
// after them, so that readers find the types of elements before the types which connect them. The kind of a type is
// read from its recording, which is generated from the code of the API.

const REPO_ROOT = join(import.meta.dirname, "../../../..");
const PAGES = join(
  REPO_ROOT,
  "docs/src/data/pages/03-reference/05-schemas/07-built-in-schemas",
);
const RECORDINGS = join(REPO_ROOT, "tests/Recordings/built-in-schemas");

interface SchemaPage {
  file: string;
  position: number;
  recording: string;
  kind: string;
}

function readPages(): SchemaPage[] {
  return readdirSync(PAGES)
    .filter((file) => file.endsWith(".mdx"))
    .sort()
    .map((file) => {
      const content = readFileSync(join(PAGES, file), "utf-8");
      const recording = /built-in-schemas\/([^/'"]+)\.json/.exec(content)?.[1];
      if (recording === undefined) {
        throw new Error(`${file} does not import a recording.`);
      }
      const kind = JSON.parse(
        readFileSync(join(RECORDINGS, `${recording}.json`), "utf-8"),
      ).kind as string;
      return {
        file,
        position: Number.parseInt(file.split("-")[0], 10),
        recording,
        kind,
      };
    });
}

describe("pages of the built-in schemas", () => {
  const pages = readPages();

  it("list node types before relation types", () => {
    const kinds = pages.map((page) => page.kind);
    const firstRelation = kinds.indexOf("relation");
    expect(firstRelation, "there are no relation types").toBeGreaterThan(0);
    const nodesAfterRelations = pages
      .slice(firstRelation)
      .filter((page) => page.kind !== "relation")
      .map((page) => page.file);
    expect(
      nodesAfterRelations,
      "node types after a relation type in the sidebar",
    ).toEqual([]);
  });

  it("have unique, ascending numbers", () => {
    const positions = pages.map((page) => page.position);
    expect(new Set(positions).size).toBe(positions.length);
    expect(positions).toEqual([...positions].sort((a, b) => a - b));
  });

  it("exist for every recording and the other way round", () => {
    const recorded = readdirSync(RECORDINGS)
      .filter((file) => file.endsWith(".json"))
      .map((file) => file.replace(/\.json$/, ""))
      .sort();
    expect(pages.map((page) => page.recording).sort()).toEqual(recorded);
    for (const page of pages) {
      expect(existsSync(join(RECORDINGS, `${page.recording}.json`))).toBe(true);
    }
  });
});
