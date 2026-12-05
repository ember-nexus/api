// Reads the inventory of Expr (docs/src/data/expr/inventory.json), which lib/Expr generates and a Go test keeps up to
// date: the builtins, the functions of Ember Nexus and the operators which expressions can use.
import inventory from "../data/expr/inventory.json";

export interface ExprOperator {
  operator: string;
  precedence: number;
  associativity: string;
}

export const exprInventory = inventory as {
  exprVersion: string;
  builtins: { name: string; predicate: boolean }[];
  functions: {
    name: string;
    signatures: string[];
    predicate: boolean;
    contexts: string[];
  }[];
  operators: { unary: ExprOperator[]; binary: ExprOperator[] };
};

const CONTEXT_NAMES: Record<string, string> = {
  playground: "playground",
  rules: "schema rules",
  search: "search expressions",
};

/** "Available in schema rules, search expressions and the playground." */
export function exprFunctionContexts(name: string): string {
  const fn = exprInventory.functions.find((f) => f.name === name);
  if (!fn)
    throw new Error(
      `The Expr function ${name} does not exist (docs/src/data/expr/inventory.json).`,
    );
  const order = ["rules", "search", "playground"];
  const names = order
    .filter((c) => fn.contexts.includes(c))
    .map((c) => (c === "playground" ? "the playground" : CONTEXT_NAMES[c]));
  const list =
    names.length > 1
      ? `${names.slice(0, -1).join(", ")} and ${names[names.length - 1]}`
      : names[0];
  return `Available in ${list}.`;
}

/** Operators grouped by precedence, from the lowest to the highest. */
export function exprOperatorGroups(
  operators: ExprOperator[],
): ExprOperator[][] {
  const groups = new Map<number, ExprOperator[]>();
  for (const op of operators) {
    groups.set(op.precedence, [...(groups.get(op.precedence) ?? []), op]);
  }
  return [...groups.entries()].sort(([a], [b]) => a - b).map(([, ops]) => ops);
}

export const EXPR_PLAYGROUND_PATH =
  "/reference/formats-and-languages/expr-lang/playground";
