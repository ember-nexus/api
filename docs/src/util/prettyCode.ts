/** Lines of formatted code are at most this long, where the code allows it. */
const MAX_WIDTH = 56;

/** Strings, comments and quoted names, which are never changed. */
const LITERAL = /"(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*'|`[^`]*`/y;
const OPEN = "([{";
const CLOSE = ")]}";

type Item = string | Group;
/** Brackets and what is in them. */
interface Group {
  open: string;
  items: Item[];
}

/** Splits code into brackets and tokens; whitespace is a single blank. */
function parse(code: string): Item[] | null {
  const root: Item[] = [];
  const stack: Group[] = [];
  let items = root;
  for (let i = 0; i < code.length;) {
    LITERAL.lastIndex = i;
    const token =
      LITERAL.exec(code)?.[0] ??
      /^(?:\s+|\w+|\|\||&&|\?\?|\?\.|[<>=!]=|=~|\.\.|[\s\S])/.exec(
        code.slice(i),
      )![0];
    i += token.length;
    if (OPEN.includes(token)) {
      const group: Group = { items: [], open: token };
      items.push(group);
      stack.push(group);
      items = group.items;
    } else if (CLOSE.includes(token)) {
      const group = stack.pop();
      if (OPEN.indexOf(group?.open ?? "") !== CLOSE.indexOf(token)) return null;
      items = stack.at(-1)?.items ?? root;
    } else if (/^\s/.test(token)) {
      if (items.length > 0) items.push(" ");
    } else items.push(token);
  }
  return stack.length === 0 ? root : null;
}

const flat = (items: Item[]): string =>
  items
    .map((item) =>
      typeof item === "string"
        ? item
        : item.open + flat(item.items) + CLOSE[OPEN.indexOf(item.open)],
    )
    .join("")
    .trim();

/** Splits before (or with `after`: after) the tokens for which `isSeparator` holds. */
function split(
  items: Item[],
  isSeparator: (token: string, index: number) => boolean,
  after = false,
): Item[][] {
  const parts: Item[][] = [[]];
  items.forEach((item, index) => {
    const separates = typeof item === "string" && isSeparator(item, index);
    if (separates && !after) parts.push([]);
    parts.at(-1)!.push(item);
    if (separates && after) parts.push([]);
  });
  return parts.filter((part) => flat(part) !== "");
}

/** Where a long expression is split, the weakest operators first. */
function splitExpr(items: Item[]): Item[][] {
  let parts = split(items, (token) => token === ";", true);
  if (parts.length > 1) return parts;
  // `:` only belongs to `?` if there is one, it also separates keys and the ends of a slice
  const condition = items.indexOf("?");
  for (const isSeparator of [
    (token: string, index: number): boolean =>
      condition >= 0 && (token === "?" || (token === ":" && index > condition)),
    (token: string): boolean => token === "|",
    (token: string): boolean => token === "||" || token === "or",
    (token: string): boolean => token === "&&" || token === "and",
    (token: string): boolean => token === "??",
  ]) {
    parts = split(items, isSeparator);
    if (parts.length > 1) return parts;
  }
  return [items];
}

function printExpr(items: Item[], indent: number): string {
  const line = flat(items);
  if (indent + line.length <= MAX_WIDTH) return line;
  const pad = "\n" + " ".repeat(indent);

  const parts = splitExpr(items);
  if (parts.length > 1) {
    const isList = flat(parts[0]).endsWith(";");
    return parts
      .map((part, index) =>
        printExpr(part, index === 0 || isList ? indent : indent + 2),
      )
      .join(isList ? pad : pad + "  ");
  }

  // the longest bracket gets its own lines
  const longest = items
    .filter((item): item is Group => typeof item !== "string")
    .sort((a, b) => flat(b.items).length - flat(a.items).length)
    .at(0);
  if (!longest || flat(longest.items).length < 12) return line;
  return items
    .map((item) => {
      if (item !== longest)
        return typeof item === "string" ? item : flat([item]);
      const lines = split(item.items, (token) => token === ",", true).map(
        (part) => pad + "  " + printExpr(part, indent + 2),
      );
      return item.open + lines.join("") + pad + CLOSE[OPEN.indexOf(item.open)];
    })
    .join("")
    .trim();
}

/** Breaks a long Expr expression into lines. Only whitespace is changed. */
export function formatExpr(code: string): string {
  // comments end with the line, and blocks of `if` have no good place for a break
  if (/\/\/|\/\*|\bif\b.*\{/.test(code)) return code.trim();
  const items = parse(code);
  return items ? printExpr(items, 0) : code.trim();
}

const CLAUSES = new Set([
  "CALL",
  "LIMIT",
  "MATCH",
  "OFFSET",
  "OPTIONAL",
  "ORDER",
  "RETURN",
  "SKIP",
  "UNION",
  "UNWIND",
  "WHERE",
  "WITH",
]);

/** Starts a new line for every clause of a Cypher query. Only whitespace is changed. */
export function formatCypher(code: string): string {
  if (/\/\/|\/\*/.test(code)) return code.trim();
  const items = parse(code);
  if (!items) return code.trim();

  // the word before a token
  const before = (index: number): string => {
    const previous = items.slice(0, index).findLast((item) => item !== " ");
    return typeof previous === "string" ? previous.toUpperCase() : "";
  };
  return split(items, (token, index) => {
    const word = token.toUpperCase();
    if (!CLAUSES.has(word)) return false;
    const previous = before(index);
    if ([".", ":", "$"].includes(previous)) return false;
    if (word === "WITH") return !["ENDS", "STARTS"].includes(previous);
    return !(word === "MATCH" && previous === "OPTIONAL");
  })
    .flatMap((clause) => {
      if (flat(clause).length <= MAX_WIDTH) return [flat(clause)];
      const isWhere = /^where\b/i.test(flat(clause));
      return split(
        clause,
        (token) => (isWhere ? /^(?:and|or|xor)$/i.test(token) : token === ","),
        !isWhere,
      ).map((part, index) => (index === 0 ? "" : "  ") + flat(part));
    })
    .join("\n");
}
