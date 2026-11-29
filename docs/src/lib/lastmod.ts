// `<lastmod>` for the sitemap: the last git modification date of the page's source file. Pages
// rendered from the API spec (endpoints, schemas) use the newer of their own `.mdx` and
// `swagger.json`, since a spec change alters their output too.
//
// Dates come from git directly when the docs are built inside a checkout, or from
// `src/data/lastmod.json` (see `scripts/generate-lastmod.mjs`) when they aren't - e.g. the
// production Docker build, whose context is only `docs/`. Without either, pages get no lastmod.
import { existsSync, readFileSync, readdirSync, statSync } from "node:fs";
import { join } from "node:path";

import { commandPath, endpointPath, pagePath } from "./routes.ts";
// @ts-expect-error plain .mjs script, shared with the CLI entry point
import { contentFiles, gitDates } from "../../scripts/generate-lastmod.mjs";

const SWAGGER = "src/data/swagger.json";

function loadDates(): Record<string, string> {
  const fromGit: Record<string, string> = gitDates(contentFiles());
  if (Object.keys(fromGit).length > 0) return fromGit;
  const file = "src/data/lastmod.json";
  return existsSync(file)
    ? (JSON.parse(readFileSync(file, "utf8")) as Record<string, string>)
    : {};
}

function walk(dir: string): string[] {
  return readdirSync(dir).flatMap((name) => {
    const full = join(dir, name);
    return statSync(full).isDirectory() ? walk(full) : [full];
  });
}

const frontmatter = (file: string, key: string): string | undefined =>
  new RegExp(`^${key}:\\s*(.+?)\\s*$`, "m").exec(
    readFileSync(file, "utf8").split(/^---$/m)[1] ?? "",
  )?.[1];

/** Site path ("/guide/x") -> ISO date, for every page whose source is known. */
export function buildLastmodMap(): Map<string, string> {
  const dates = loadDates();
  const map = new Map<string, string>();
  const swagger = dates[SWAGGER];
  const newest = (...ds: (string | undefined)[]): string | undefined =>
    ds
      .filter((d): d is string => d !== undefined)
      .sort((a, b) => Date.parse(b) - Date.parse(a))[0];
  const set = (path: string, date: string | undefined): void => {
    if (date) map.set(path, date);
  };

  for (const file of walk("src/data/pages")) {
    const id = file
      .slice("src/data/pages/".length)
      .replace(/\.mdx?$/, "")
      .replace(/\/index$/, "");
    const date = dates[file];
    // `pagePath("index")` is "/index" - the homepage is "/" (see lib/sidebar.ts).
    set(id === "index" ? "/" : pagePath(id), date);
    if (id === "swagger") set("/swagger", newest(date, swagger));
  }
  for (const file of walk("src/data/endpoints")) {
    const endpoint = frontmatter(file, "endpoint");
    if (endpoint) set(endpointPath(endpoint), newest(dates[file], swagger));
  }
  for (const file of walk("src/data/commands")) {
    const command = frontmatter(file, "command");
    if (command) set(commandPath(command), dates[file]);
  }
  return map;
}

/** Every `/openapi-schema/*` page is generated from swagger.json alone. */
export const schemaLastmod = (): string | undefined => loadDates()[SWAGGER];
