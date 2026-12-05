// The Expr playground runs the WebAssembly build of lib/Expr in a web worker. These tests run it in a real browser:
// the module loads only on its page, expressions are evaluated with the functions of the API, element inputs get the
// variables of rules, and expressions which run too long are stopped by terminating the worker.
import { type Page, expect, test } from "@playwright/test";

const PLAYGROUND = "/reference/formats-and-languages/expr-lang/playground";

async function evaluate(page: Page, expression: string, input?: string): Promise<void> {
  if (input !== undefined) await page.locator("[data-input]").fill(input);
  await page.locator("[data-expression]").fill(expression);
  await page.locator("[data-run]").click();
}

const output = (page: Page) => page.locator("[data-output]");

test("the module is only loaded on the playground page", async ({ page }) => {
  const wasmRequests: string[] = [];
  page.on("request", (request) => {
    if (request.url().endsWith(".wasm")) wasmRequests.push(request.url());
  });
  await page.goto("/reference/formats-and-languages/expr-lang", { waitUntil: "networkidle" });
  expect(wasmRequests).toEqual([]);

  await page.goto(PLAYGROUND);
  await expect(page.locator("[data-status]")).toHaveText(/^Expr v\d+\.\d+\.\d+/, { timeout: 30_000 });
  expect(wasmRequests).toHaveLength(1);
});

test("the default example evaluates a geo rule against an element", async ({ page }) => {
  await page.goto(PLAYGROUND);
  await expect(output(page)).toHaveText("true", { timeout: 30_000 });
  await expect(page.locator("[data-variables]")).toContainText('"elementType": "Place"');
});

test("raw JSON, geo functions, errors and the timeout", async ({ page }) => {
  await page.goto(PLAYGROUND);
  await expect(page.locator("[data-status]")).toHaveText(/^Expr v/, { timeout: 30_000 });
  await page.locator("[data-mode]").selectOption("raw");

  await evaluate(page, "round(geoDistance(a, b))", JSON.stringify({ a: { type: "Point", coordinates: [0, 0] }, b: { type: "Point", coordinates: [1, 0] } }));
  await expect(output(page)).toHaveText("111195");
  await expect(output(page)).not.toHaveAttribute("data-error");

  await evaluate(page, "geoAlt(a)");
  await expect(output(page)).toContainText("Runtime error:");
  await expect(output(page)).toContainText("the point has no altitude");
  await expect(output(page)).toHaveAttribute("data-error");

  await evaluate(page, "1 +");
  await expect(output(page)).toContainText("Compile error:");

  await evaluate(page, "1", "{ not json");
  await expect(output(page)).toContainText("Invalid input");

  // 100^5 iterations: Expr has no loops, but nested closures over a list run long enough to hit the timeout
  const list = JSON.stringify({ r: Array.from({ length: 100 }, (_, i) => i) });
  await evaluate(page, "all(r, {all(r, {all(r, {all(r, {all(r, {true})})})})})", list);
  await expect(output(page)).toContainText("stopped after 3 seconds", { timeout: 15_000 });

  // a new worker takes over
  await evaluate(page, "len(r)");
  await expect(output(page)).toHaveText("100", { timeout: 30_000 });
});

test("examples of the documentation open in the playground", async ({ page }) => {
  await page.goto("/reference/formats-and-languages/expr-lang/geo-functions");
  await page.locator(".expr-example a", { hasText: "Open in playground" }).first().click();
  await expect(page).toHaveURL(new RegExp(`${PLAYGROUND}#expression=`));
  await expect(page.locator("[data-expression]")).toHaveValue("geoPoint(13.405, 52.52)");
  // the example has no input, so the input of the default preset is not kept
  await expect(page.locator("[data-input]")).toHaveValue("");
  await expect(output(page)).toContainText('"type": "Point"', { timeout: 30_000 });
});
