// Loads every page the build actually produced (from dist/sitemap-0.xml, so
// this can't drift from the real route list) once each, and asserts it
// didn't log a console error or throw an uncaught exception. This is the
// check that catches broken client-side JS (Alpine directives, the G6 graph
// viewer, ...) that no vitest-level test can see.
//
// It also runs an axe-core accessibility scan, but — per team decision — that's
// informative only for now: violations are logged and attached to the report,
// never fail the test. The scan is the most expensive part of a page (it takes
// about three quarters of the time of the whole test), and pages of one group
// (same parent path, e.g. /api/*) share their template, so only one randomly
// chosen page per group is scanned in a run. The choice comes from AXE_SEED
// (set in playwright.config.ts, printed in the first test), so every page is
// scanned eventually and a run can be repeated.
import { readFileSync } from "node:fs";
import { join } from "node:path";

import AxeBuilder from "@axe-core/playwright";
import { expect, test } from "@playwright/test";

const SITEMAP_PATH = join(import.meta.dirname, "../../dist/sitemap-0.xml");

function loadRoutes(): string[] {
  const xml = readFileSync(SITEMAP_PATH, "utf-8");
  const locs = [...xml.matchAll(/<loc>(.*?)<\/loc>/g)].map((m) => m[1]);
  return locs.map((loc) => new URL(loc).pathname);
}

/** Pages with the same parent path share their template; root level pages form the group "/". */
function groupOf(route: string): string {
  const parent = route.replace(/\/+$/, "").replace(/\/[^/]*$/, "");
  return parent === "" ? "/" : parent;
}

/** Small seeded generator (mulberry32), so all workers make the same choice. */
function createRandom(seed: number): () => number {
  let state = seed >>> 0;
  return () => {
    state = (state + 0x6d2b79f5) >>> 0;
    let t = state;
    t = Math.imul(t ^ (t >>> 15), t | 1);
    t ^= t + Math.imul(t ^ (t >>> 7), t | 61);
    return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
  };
}

/** One page per group, chosen by the seed; groups are visited in sorted order so the choice is stable. */
function pickPagesForAxe(allRoutes: string[], seed: number): Set<string> {
  const random = createRandom(seed);
  const groups = new Map<string, string[]>();
  for (const route of allRoutes) {
    const group = groupOf(route);
    groups.set(group, [...(groups.get(group) ?? []), route]);
  }
  return new Set(
    [...groups.keys()].sort().map((group) => {
      const members = [...(groups.get(group) as string[])].sort();
      return members[Math.floor(random() * members.length)];
    }),
  );
}

const routes = loadRoutes();
const axeSeed = Number(process.env.AXE_SEED ?? "0");
const axeRoutes = pickPagesForAxe(routes, axeSeed);

test.describe.configure({ mode: "parallel" });

test("at least one route was found in the sitemap", () => {
  expect(routes.length).toBeGreaterThan(0);
  console.log(
    `[axe] AXE_SEED=${axeSeed}: scanning ${axeRoutes.size} of ${routes.length} pages (one per group): ${[...axeRoutes].sort().join(", ")}`,
  );
});

test("every group of pages has a page for the accessibility scan", () => {
  const groups = new Set(routes.map(groupOf));
  expect(axeRoutes.size).toBe(groups.size);
  for (const route of axeRoutes) {
    expect(routes).toContain(route);
  }
});

for (const route of routes) {
  test(`page health — ${route}`, async ({ page }, testInfo) => {
    // the scan of a long page takes more than 10 s alone, and more than the default timeout while the suite runs
    if (axeRoutes.has(route)) test.slow();

    const consoleErrors: string[] = [];
    page.on("console", (msg) => {
      if (msg.type() !== "error") return;
      // External requests are blocked on purpose (see playwright.config.ts); their
      // "Failed to load resource" console errors are expected and not a page defect.
      const url = msg.location().url;
      if (url && new URL(url).origin !== new URL(page.url()).origin) return;
      consoleErrors.push(msg.text());
    });

    const pageErrors: string[] = [];
    page.on("pageerror", (err) => pageErrors.push(err.message));

    const response = await page.goto(route, { waitUntil: "networkidle" });
    expect(response?.status(), `HTTP status for ${route}`).toBeLessThan(400);

    // Informative-only accessibility scan of the page chosen for its group — never fails this test.
    const axeResults = axeRoutes.has(route) ? await new AxeBuilder({ page }).analyze() : null;
    if (axeResults !== null && axeResults.violations.length > 0) {
      await testInfo.attach("axe-violations.json", {
        body: JSON.stringify(axeResults.violations, null, 2),
        contentType: "application/json",
      });
      console.log(
        `[axe] ${route}: ${axeResults.violations.length} violation type(s), ` +
          axeResults.violations.map((v) => `${v.id} (${v.impact})`).join(", "),
      );
    }

    expect(consoleErrors, "console.error messages").toEqual([]);
    expect(pageErrors, "uncaught exceptions").toEqual([]);
  });
}
