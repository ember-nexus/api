import { globSync, readFileSync } from "node:fs";
import { resolve } from "node:path";

export interface Endpoint {
  /** Slug of the page, e.g. `get-element`. */
  endpoint: string;
  method: string;
  name: string;
  /** E.g. `/<uuid>/file`. */
  url: string;
}

export interface FoundEndpoint {
  end: number;
  endpoint: Endpoint;
  start: number;
}

/** A request with the place of its URL in the code. */
export interface ApiRequest {
  end: number;
  method: string;
  path: string;
  start: number;
}

/** A word of a shell command, quotes included; it ends at a blank or at the end of the command. */
const WORD = /(?:"(?:\\[\s\S]|[^"\\])*"|'[^']*'|\\[^\n]|[^\s"'\\|;&)])+/y;
const GAP = /(?:[ \t]|\\\r?\n)+/y;
/** The address of the API: a variable for it, or an example. */
const API =
  /^["']?(?:\$(?:EMBER_NEXUS|API)|\$\{(?:EMBER_NEXUS|API)\}|https?:\/\/(?:api\.example\.com|reference-dataset\.ember-nexus\.dev|localhost)(?::\d+)?)(?=[/?"']|$)/;
const ID = /^(?:[0-9A-Za-z]{37}|\$\w+|\$\{\w+\}|<[^>]+>|\{[^}]+\})$/;

function matches(url: string, path: string): boolean {
  const template = url.split("/");
  const segments = path.split("/");
  return (
    (template.at(-1) === "<path>"
      ? segments.length >= template.length
      : segments.length === template.length) &&
    template.every((part, index) => {
      if (part === "<uuid>") return ID.test(segments[index]);
      return part.startsWith("<")
        ? segments[index] !== ""
        : part === segments[index];
    })
  );
}

/** Finds the requests which `curl` commands send to the API. */
export function findRequests(code: string): ApiRequest[] {
  const found: ApiRequest[] = [];
  for (const { index } of code.matchAll(/(?<![\w./-])curl(?=\s)/g)) {
    let method: string | null = null;
    let implied = "GET";
    let url: { path: string; start: number; end: number } | null = null;
    let previous = "";
    let position = index + 4;
    for (;;) {
      GAP.lastIndex = position;
      position += GAP.exec(code)?.[0].length ?? 0;
      WORD.lastIndex = position;
      const word = WORD.exec(code)?.[0];
      if (!word) break;
      const request = /^(?:-X|--request=)(\w+)$/.exec(word);
      if (request) method = request[1];
      else if (["--request", "-X"].includes(previous))
        method = word.replace(/["']/g, "");
      else if (/^(?:-I|--head)$/.test(word)) implied = "HEAD";
      else if (/^(?:-T|--upload-file)$/.test(word)) implied = "PUT";
      else if (/^(?:-d|-F|--data.*|--form.*|--json)$/.test(word))
        implied = "POST";
      else if (!url && API.test(word)) {
        const path = word
          .replace(API, "")
          .replace(/["']/g, "")
          .split(/[?#]/)[0];
        const quote = /^["']/.test(word) ? 1 : 0;
        url = {
          end: position + word.length - quote,
          path: path || "/",
          start: position + quote,
        };
      }
      previous = word;
      position += word.length;
    }
    if (url) found.push({ ...url, method: (method ?? implied).toUpperCase() });
  }
  return found;
}

/** Finds the URLs of `curl` commands which belong to an endpoint of the API. */
export function findEndpoints(
  code: string,
  endpoints: Endpoint[],
): FoundEndpoint[] {
  return findRequests(code).flatMap(({ end, method, path, start }) => {
    // the address with the fewest variable parts is the exact one: `/search`, not `/<uuid>`
    const endpoint = endpoints
      .filter((e) => e.method.toUpperCase() === method && matches(e.url, path))
      .sort((a, b) => a.url.split("<").length - b.url.split("<").length)
      .at(0);
    return endpoint ? [{ end, endpoint, start }] : [];
  });
}

/** Reads all endpoints of the API from the head of their pages. */
export function readEndpoints(): Endpoint[] {
  const directory = resolve("src/data/endpoints");
  return globSync("**/*.mdx", { cwd: directory }).map((file) => {
    const source = readFileSync(resolve(directory, file), "utf8");
    const field = (name: string): string =>
      new RegExp(`^${name}: *(.+?) *$`, "m")
        .exec(source)?.[1]
        .replace(/^(["'])(.*)\1$/, "$2") ?? "";
    return {
      endpoint: field("endpoint"),
      method: field("method").toUpperCase(),
      name: field("name"),
      url: field("endpointUrl"),
    };
  });
}
