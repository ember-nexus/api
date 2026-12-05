// Client side logic of the Expr playground (`src/component/ExprPlayground.astro`): the engine runs in a web worker
// (`exprPlayground.worker.ts`), which loads the WebAssembly build of lib/Expr (`public/expr-playground/`, built by
// `scripts/build-expr-wasm.mjs`). Expr can not interrupt a running program, so an evaluation which takes longer than
// the timeout terminates the worker; the next evaluation starts a new one.

export type InputMode = "element" | "raw";

export interface EvaluationResponse {
  value?: unknown;
  error?: string;
  /** input, compile, runtime, encode, panic, timeout, cancelled or load */
  kind?: string;
}

export interface PlaygroundState {
  expression: string;
  input: string;
  mode: InputMode;
}

type WorkerMessage =
  | { type: "ready"; exprVersion: string }
  | { type: "result"; id: number; response: string }
  | { type: "fatal"; error: string };

/** Evaluations which take longer are stopped. */
export const TIMEOUT_MS = 3000;

export class ExprEngine {
  private worker: Worker | null = null;
  private ready: Promise<string> | null = null;
  private nextId = 1;
  private pending = new Map<number, (response: EvaluationResponse) => void>();
  private fail: ((error: string) => void) | null = null;

  constructor(private readonly timeoutMs: number = TIMEOUT_MS) {}

  /** Starts the worker and loads the engine, resolves with the version of Expr. */
  load(): Promise<string> {
    if (this.ready) return this.ready;
    const worker = new Worker(
      new URL("./exprPlayground.worker.ts", import.meta.url),
      { name: "expr-playground" },
    );
    this.worker = worker;
    this.ready = new Promise<string>((resolve, reject) => {
      this.fail = (error): void => {
        this.reset();
        reject(new Error(error));
      };
      worker.addEventListener(
        "message",
        (event: MessageEvent<WorkerMessage>) => {
          const message = event.data;
          if (message.type === "ready") {
            resolve(message.exprVersion);
          } else if (message.type === "fatal") {
            this.fail?.(message.error);
          } else {
            const callback = this.pending.get(message.id);
            this.pending.delete(message.id);
            callback?.(JSON.parse(message.response) as EvaluationResponse);
          }
        },
      );
      worker.addEventListener("error", (event) =>
        this.fail?.(event.message || "the engine could not be started"),
      );
      worker.postMessage({ type: "load" });
    });
    return this.ready;
  }

  /**
   * Evaluates an expression. An evaluation which is still running is cancelled first (its result would be outdated
   * anyway): the worker can only run one program at a time and Expr can not be interrupted, so the worker is replaced.
   */
  async evaluate(
    expression: string,
    parameters: Record<string, unknown>,
  ): Promise<EvaluationResponse> {
    if (this.pending.size > 0) {
      this.reset({ error: "The evaluation was cancelled.", kind: "cancelled" });
    }
    try {
      await this.load();
    } catch (error) {
      return {
        error: `The engine could not be loaded: ${(error as Error).message}`,
        kind: "load",
      };
    }
    const worker = this.worker!;
    const id = this.nextId++;
    return new Promise<EvaluationResponse>((resolve) => {
      const timer = window.setTimeout(() => {
        this.reset({
          error: `The evaluation was stopped after ${this.timeoutMs / 1000} seconds. Expr has no loops, but nested closures over long lists can run for a long time; the API limits the runtime of expressions as well.`,
          kind: "timeout",
        });
      }, this.timeoutMs);
      this.pending.set(id, (response) => {
        window.clearTimeout(timer);
        resolve(response);
      });
      worker.postMessage({
        type: "evaluate",
        id,
        request: JSON.stringify({ expression, parameters }),
      });
    });
  }

  /**
   * Terminates the worker, e.g. after a timeout, and answers the evaluations which are still waiting with the response;
   * the next evaluation starts a new worker.
   */
  reset(
    response: EvaluationResponse = {
      error: "The engine was restarted.",
      kind: "cancelled",
    },
  ): void {
    this.worker?.terminate();
    this.worker = null;
    this.ready = null;
    this.fail = null;
    const callbacks = [...this.pending.values()];
    this.pending.clear();
    for (const callback of callbacks) callback(response);
  }
}

/**
 * Builds the variables of an expression from the parsed input. In the mode `element`, the input is an element as the
 * API returns it (`{"type": ..., "id": ..., "data": {...}}`) and the variables are the ones of schema rules for its
 * creation; in the mode `raw`, the input object is used as it is.
 */
export function buildParameters(
  input: unknown,
  mode: InputMode,
): Record<string, unknown> {
  if (input === null || typeof input !== "object" || Array.isArray(input)) {
    throw new Error("The input has to be a JSON object.");
  }
  if (mode === "raw") return input as Record<string, unknown>;
  const element = input as Record<string, unknown>;
  if (typeof element.type !== "string") {
    throw new Error(
      'An element needs the member "type", e.g. {"type": "Place", "data": {...}}. Use the input type "Raw JSON" for other objects.',
    );
  }
  const data = element.data ?? {};
  if (data === null || typeof data !== "object" || Array.isArray(data)) {
    throw new Error('The member "data" of an element has to be an object.');
  }
  // internal properties (prefix `_`) are not part of what rules see
  const document = Object.fromEntries(
    Object.entries(data).filter(([key]) => !key.startsWith("_")),
  );
  return {
    operation: "create",
    elementType: element.type,
    document,
    previous: {},
    changes: document,
    user: { id: null },
    file: null,
  };
}

/** Writes the state into the fragment of a URL, so that expressions can be shared and examples linked. */
export function encodeState(state: PlaygroundState): string {
  const params = new URLSearchParams();
  params.set("expression", state.expression);
  if (state.input.trim() !== "") params.set("input", state.input);
  params.set("mode", state.mode);
  return params.toString();
}

export function decodeState(fragment: string): Partial<PlaygroundState> {
  const params = new URLSearchParams(fragment.replace(/^#/, ""));
  const state: Partial<PlaygroundState> = {};
  const expression = params.get("expression");
  if (expression !== null) state.expression = expression;
  const input = params.get("input");
  if (input !== null) state.input = input;
  const mode = params.get("mode");
  if (mode === "element" || mode === "raw") state.mode = mode;
  return state;
}

/** JSON on one line, with a space after commas and colons. */
function compactJson(value: unknown): string {
  if (Array.isArray(value)) return `[${value.map(compactJson).join(", ")}]`;
  if (value !== null && typeof value === "object") {
    const members = Object.entries(value as Record<string, unknown>)
      .filter(([, v]) => v !== undefined)
      .map(([k, v]) => `${JSON.stringify(k)}: ${compactJson(v)}`);
    return `{${members.join(", ")}}`;
  }
  return JSON.stringify(value) ?? "null";
}

/**
 * @param indent the indentation of the lines of the value
 * @param column the column at which the value starts, after the key of an object member
 */
function formatValue(
  value: unknown,
  width: number,
  indent: number,
  column: number,
): string {
  const compact = compactJson(value);
  if (
    column + compact.length <= width ||
    value === null ||
    typeof value !== "object"
  ) {
    return compact;
  }
  const pad = " ".repeat(indent + 2);
  const lines = Array.isArray(value)
    ? value.map(
        (item) => pad + formatValue(item, width, indent + 2, indent + 2),
      )
    : Object.entries(value as Record<string, unknown>)
        .filter(([, v]) => v !== undefined)
        .map(([key, item]) => {
          const prefix = `${JSON.stringify(key)}: `;
          return (
            pad +
            prefix +
            formatValue(item, width, indent + 2, indent + 2 + prefix.length)
          );
        });
  const [open, close] = Array.isArray(value) ? ["[", "]"] : ["{", "}"];
  return `${open}\n${lines.join(",\n")}\n${" ".repeat(indent)}${close}`;
}

/**
 * Pretty prints JSON, but keeps arrays and objects on one line while they fit into the width, so that e.g. the
 * coordinates of a GeoJSON geometry stay readable.
 */
export function formatJson(value: unknown, width = 80): string {
  return formatValue(value, width, 0, 0);
}
