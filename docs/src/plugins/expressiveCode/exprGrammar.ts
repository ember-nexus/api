import type { LanguageRegistration } from "shiki";

import inventory from "../../data/expr/inventory.json" with { type: "json" };

const isWord = (value: string): boolean => /^\w+$/.test(value);
const escape = (value: string): string =>
  value.replace(/[.*+?^${}()|[\]\\]/g, "\\$&");
/** The longest first, so that `>=` is not read as `>` and `=`. */
const anyOf = (values: string[]): string =>
  [...new Set(values)]
    .sort((a, b) => b.length - a.length)
    .map(escape)
    .join("|");

const operators = [
  ...inventory.operators.unary,
  ...inventory.operators.binary,
].map(({ operator }) => operator);
const words = [...operators.filter(isWord), "let", "if", "else"];
const symbols = [...operators.filter((o) => !isWord(o)), "?", ":", "?."];

/**
 * TextMate grammar of Expr (https://expr-lang.org), for code blocks with the language `expr` and for expressions in
 * JSON (`embeddedLanguages.ts`). Builtins, the functions of Ember Nexus and the operators come from the generated
 * inventory, so new functions are highlighted without a change here. A call of an unknown function is not highlighted.
 */
export const exprGrammar: LanguageRegistration = {
  displayName: "Expr",
  name: "expr",
  patterns: [
    { match: "//.*$", name: "comment.line.double-slash.expr" },
    { begin: "/\\*", end: "\\*/", name: "comment.block.expr" },
    {
      begin: '"',
      end: '"',
      name: "string.quoted.double.expr",
      patterns: [{ match: "\\\\.", name: "constant.character.escape.expr" }],
    },
    {
      begin: "'",
      end: "'",
      name: "string.quoted.single.expr",
      patterns: [{ match: "\\\\.", name: "constant.character.escape.expr" }],
    },
    { begin: "`", end: "`", name: "string.quoted.other.raw.expr" },
    {
      match:
        "(?<![\\w.])(?:0[xX][\\da-fA-F_]+|0[bB][01_]+|0[oO][0-7_]+|\\d[\\d_]*(?:\\.(?!\\.)[\\d_]+)?(?:[eE][+-]?\\d+)?)\\b",
      name: "constant.numeric.expr",
    },
    // properties can have the name of a function or operator: `document.count`, `{type: 1}`
    {
      match: "(?<=[\\w)\\]]\\??\\.)[A-Za-z_]\\w*",
      name: "variable.other.property.expr",
    },
    { match: "\\b(?:true|false|nil)\\b", name: "constant.language.expr" },
    // `#` is the current item in predicates, `#acc` the accumulator of `reduce`, `$env` all variables
    { match: "#(?:acc|index)?|\\$env\\b", name: "variable.language.this.expr" },
    {
      match: `\\b(?:${anyOf(words)})\\b(?!\\s*:)`,
      name: "keyword.operator.word.expr",
    },
    {
      match: `\\b(?:${anyOf(inventory.functions.map(({ name }) => name))})(?=\\s*\\()`,
      name: "support.function.ember-nexus.expr",
    },
    {
      match: `\\b(?:${anyOf(inventory.builtins.map(({ name }) => name))})(?=\\s*\\()`,
      name: "support.function.builtin.expr",
    },
    { match: anyOf(symbols), name: "keyword.operator.expr" },
    { match: "[A-Za-z_]\\w*", name: "variable.other.expr" },
  ],
  repository: {},
  scopeName: "source.expr",
};
