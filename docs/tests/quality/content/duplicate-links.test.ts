import { readFileSync, readdirSync } from "fs";
import { join, relative } from "path";

import { describe, expect, it } from "vitest";

// Links which repeat on the same page make it noisy: a reader sees the same blue text over and over. This suite scans
// the content of every page (the .mdx sources, so generated parts like the header of endpoint pages with their MDN,
// http.dev and guide links are not part of it) and reports
// - an error for the same target linked twice with the same text, link it once.
// - a warning for the same target linked with different texts, which can be intended, e.g. a link to the endpoint and
//   one to a section of it.
// Links inside code blocks are ignored.

const DATA_ROOT = join(import.meta.dirname, "../../../src/data");
const CONTENT_DIRS = ["pages", "endpoints", "commands"];

const LINK_RE = /(?<!!)\[((?:[^\][]|\[[^\]]*\])*)\]\(([^\s)]+)(?:\s+(?:"[^"]*"|'[^']*'))?\)/g;

interface Link {
  text: string;
  target: string;
  line: number;
}

function findMdxFiles(dir: string): string[] {
  return (readdirSync(dir, { recursive: true, withFileTypes: false }) as string[])
    .filter((f) => f.endsWith(".mdx"))
    .map((f) => join(dir, f));
}

/** Blank out fenced code blocks, keeping the line numbers. */
function stripCode(source: string): string {
  return source.replace(/^(```|~~~)[^\n]*\n[\s\S]*?^\1[^\n]*$/gm, (block) => block.replace(/[^\n]/g, " "));
}

function extractLinks(source: string): Link[] {
  const links: Link[] = [];
  stripCode(source)
    .split("\n")
    .forEach((lineText, index) => {
      for (const match of lineText.matchAll(LINK_RE)) {
        links.push({ text: match[1].trim(), target: match[2], line: index + 1 });
      }
    });
  return links;
}

interface Finding {
  file: string;
  target: string;
  lines: number[];
  texts: string[];
}

function analyze(): { errors: Finding[]; warnings: Finding[] } {
  const errors: Finding[] = [];
  const warnings: Finding[] = [];
  for (const dir of CONTENT_DIRS) {
    for (const file of findMdxFiles(join(DATA_ROOT, dir))) {
      const byTarget = new Map<string, Link[]>();
      for (const link of extractLinks(readFileSync(file, "utf-8"))) {
        if (link.target.startsWith("#")) continue;
        byTarget.set(link.target, [...(byTarget.get(link.target) ?? []), link]);
      }
      const relPath = relative(DATA_ROOT, file);
      for (const [target, links] of byTarget) {
        if (links.length < 2) continue;
        const byText = new Map<string, Link[]>();
        for (const link of links) byText.set(link.text, [...(byText.get(link.text) ?? []), link]);
        for (const [text, same] of byText) {
          if (same.length > 1) {
            errors.push({ file: relPath, target, lines: same.map((l) => l.line), texts: [text] });
          }
        }
        if (byText.size > 1) {
          warnings.push({ file: relPath, target, lines: links.map((l) => l.line), texts: [...byText.keys()] });
        }
      }
    }
  }
  return { errors, warnings };
}

const format = (f: Finding): string =>
  `${f.file}:${f.lines.join(",")} ${f.target} [${f.texts.join(" | ")}]`;

describe("content — duplicate links", () => {
  const { errors, warnings } = analyze();

  it("links a target with the same text at most once per page", () => {
    expect(errors.map(format)).toEqual([]);
  });

  it("reports targets which are linked with different texts", () => {
    if (warnings.length > 0) {
      console.warn(
        `${warnings.length} targets are linked more than once with different texts on the same page:\n` +
          warnings.map(format).join("\n"),
      );
    }
    expect(true).toBe(true);
  });
});
