import type { LanguageRegistration } from "shiki";

/**
 * TextMate grammar of Cypher, for code blocks with the language `cypher` and for queries in JSON
 * (`embeddedLanguages.ts`). It replaces the grammar of Shiki, which colors the brackets of a path, but not what stands
 * in them: labels and relation types are what a path query is about.
 */
export const cypherGrammar: LanguageRegistration = {
  displayName: "Cypher",
  name: "cypher",
  patterns: [
    { match: "//.*$", name: "comment.line.double-slash.cypher" },
    { begin: "/\\*", end: "\\*/", name: "comment.block.cypher" },
    {
      begin: '"',
      end: '"',
      name: "string.quoted.double.cypher",
      patterns: [{ match: "\\\\.", name: "constant.character.escape.cypher" }],
    },
    {
      begin: "'",
      end: "'",
      name: "string.quoted.single.cypher",
      patterns: [{ match: "\\\\.", name: "constant.character.escape.cypher" }],
    },
    // map keys look like labels without this: `{name: "x"}`
    {
      captures: { 1: { name: "variable.other.property.cypher" } },
      match: "(?<=[{,]\\s*)(\\w+|`[^`]+`)\\s*:(?=\\s)",
    },
    // `:Customer`, `:RUNS`, `|DEPENDS_ON`, `&!Archived`
    {
      captures: { 1: { name: "variable.other.object.label.cypher" } },
      match: "(?<=[(\\[\\w`])\\s*:\\s*!?(\\w+|`[^`]+`)",
    },
    {
      captures: { 1: { name: "variable.other.object.label.cypher" } },
      match: "(?<=[\\w`)])[|&]:?!?(\\w+|`[^`]+`)",
    },
    {
      match: "\\$(?:\\w+|`[^`]+`)",
      name: "variable.parameter.function.cypher",
    },
    { match: "(?<=[\\w)\\]]\\.)\\w+", name: "variable.other.property.cypher" },
    { match: "\\b\\d+(?:\\.(?!\\.)\\d+)?\\b", name: "constant.numeric.cypher" },
    {
      match: "(?i)\\b(?:true|false|null)\\b",
      name: "constant.language.cypher",
    },
    {
      match:
        "(?i)\\b(?:OPTIONAL\\s+MATCH|ORDER\\s+BY|STARTS\\s+WITH|ENDS\\s+WITH|IS\\s+NOT\\s+NULL|IS\\s+NULL|MATCH|WHERE|RETURN|UNWIND|WITH|AS|DISTINCT|SKIP|OFFSET|LIMIT|ASC|ASCENDING|DESC|DESCENDING|AND|OR|XOR|NOT|IN|CONTAINS|UNION|CALL|YIELD|CREATE|MERGE|SET|REMOVE|DETACH|DELETE|SHORTEST|ALL|ANY|CASE|WHEN|THEN|ELSE|END|EXISTS|USE)\\b(?!\\s*\\()",
      name: "keyword.control.cypher",
    },
    {
      match: "(?i)\\b(?:NOT|IN|AND|OR|XOR|WHERE|EXISTS)\\b",
      name: "keyword.control.cypher",
    },
    {
      match: "\\b[A-Za-z_][\\w.]*(?=\\s*\\()",
      name: "support.function.cypher",
    },
    {
      match: "<=|>=|<>|=~|=|(?<=\\s)[<>](?=\\s)",
      name: "keyword.operator.cypher",
    },
    { match: "\\b\\w+\\b|`[^`]+`", name: "variable.other.cypher" },
  ],
  repository: {},
  scopeName: "source.cypher",
};
