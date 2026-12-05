// Web worker of the Expr playground, see `exprPlayground.ts`. A classic worker (not a module), so that it can load
// Go's `wasm_exec.js` with importScripts. The main thread terminates it when an evaluation takes too long.

/// <reference lib="webworker" />

interface GoRuntime {
  importObject: WebAssembly.Imports;
  run(instance: WebAssembly.Instance): Promise<void>;
}

interface WorkerGlobals {
  Go: new () => GoRuntime;
  emberExprEvaluate?: (request: string) => string;
  emberExprInfo?: () => string;
}

interface WorkerScope {
  importScripts(...urls: string[]): void;
  postMessage(message: unknown): void;
  addEventListener(
    type: "message",
    listener: (event: MessageEvent) => void,
  ): void;
}

const scope = self as unknown as WorkerScope & WorkerGlobals;
const base = "/expr-playground/";

async function load(): Promise<string> {
  scope.importScripts(`${base}wasm_exec.js`);
  const go = new scope.Go();
  const response = await fetch(`${base}expr.wasm`);
  if (!response.ok) throw new Error(`expr.wasm: HTTP ${response.status}`);
  let instance: WebAssembly.Instance;
  try {
    ({ instance } = await WebAssembly.instantiateStreaming(
      response.clone(),
      go.importObject,
    ));
  } catch {
    // e.g. a server which does not send `Content-Type: application/wasm`
    ({ instance } = await WebAssembly.instantiate(
      await response.arrayBuffer(),
      go.importObject,
    ));
  }
  // runs until the module exits, which it never does: it registers its functions and waits
  void go.run(instance);
  if (!scope.emberExprEvaluate || !scope.emberExprInfo)
    throw new Error("the engine did not start");
  return (JSON.parse(scope.emberExprInfo()) as { exprVersion: string })
    .exprVersion;
}

let loading: Promise<string> | null = null;

scope.addEventListener("message", (event: MessageEvent) => {
  const message = event.data as { type: string; id?: number; request?: string };
  if (message.type === "load") {
    loading ??= load();
    loading
      .then((exprVersion) => scope.postMessage({ type: "ready", exprVersion }))
      .catch((error: unknown) =>
        scope.postMessage({
          type: "fatal",
          error: String((error as Error)?.message ?? error),
        }),
      );
    return;
  }
  if (message.type === "evaluate" && scope.emberExprEvaluate) {
    scope.postMessage({
      type: "result",
      id: message.id,
      response: scope.emberExprEvaluate(message.request ?? ""),
    });
  }
});
