// <g6-graph> in a real browser: scrolling the page over a graph scrolls the page, zooming and moving the graph work and
// can be reset, and the full screen view opens and closes without changing the page.

import { type CDPSession, type Locator, type Page, expect, test } from "@playwright/test";

const PAGE = "/getting-started/first-api-requests";

interface View {
  zoom: number;
  x: number;
  y: number;
}

function view(graph: Locator): Promise<View> {
  return graph.evaluate((element) => {
    const g6 = (
      element as unknown as {
        _graph: { getViewportByCanvas(point: number[]): number[]; getZoom(): number };
      }
    )._graph;
    const [x, y] = g6.getViewportByCanvas([0, 0]);
    return { x, y, zoom: g6.getZoom() };
  });
}

async function openGraph(page: Page): Promise<{ graph: Locator; home: View }> {
  await page.goto(PAGE);
  const graph = page.locator("g6-graph").first();
  await graph.scrollIntoViewIfNeeded();
  // the height is written when the graph was fitted
  await expect(graph).toHaveAttribute("style", /height/, { timeout: 30_000 });
  await page.waitForTimeout(500);
  return { graph, home: await view(graph) };
}

async function center(graph: Locator): Promise<[number, number]> {
  const box = (await graph.boundingBox())!;
  return [box.x + box.width / 2, box.y + box.height / 2];
}

const expectView = async (graph: Locator, expected: View): Promise<void> => {
  await expect.poll(async () => (await view(graph)).zoom).toBeCloseTo(expected.zoom, 2);
  const now = await view(graph);
  expect(Math.abs(now.x - expected.x)).toBeLessThan(1.5);
  expect(Math.abs(now.y - expected.y)).toBeLessThan(1.5);
};

test("the wheel scrolls the page and shows a hint, with Ctrl it zooms the graph", async ({ page }) => {
  const { graph, home } = await openGraph(page);
  await page.mouse.move(...(await center(graph)));
  const before = await page.evaluate(() => window.scrollY);
  await page.mouse.wheel(0, 120);
  await expect.poll(() => page.evaluate(() => window.scrollY)).toBeGreaterThan(before);
  await expectView(graph, home);
  await expect(graph.locator(".view-hint")).toHaveClass(/visible/);
  await expect(graph.locator(".view-reset")).toHaveCount(0);

  await page.mouse.move(...(await center(graph)));
  const scrolled = await page.evaluate(() => window.scrollY);
  await page.keyboard.down("Control");
  await page.mouse.wheel(0, -120);
  await page.keyboard.up("Control");
  await expect.poll(async () => (await view(graph)).zoom).toBeGreaterThan(home.zoom * 1.1);
  expect(await page.evaluate(() => window.scrollY)).toBe(scrolled);
});

test("the graph can be dragged, and the button resets the view", async ({ page }) => {
  const { graph, home } = await openGraph(page);
  const [x, y] = await center(graph);
  await page.mouse.move(x, y);
  await page.mouse.down();
  await page.mouse.move(x + 60, y + 30, { steps: 6 });
  await page.mouse.up();
  await expect.poll(async () => (await view(graph)).x - home.x).toBeCloseTo(60, 0);
  await graph.locator(".view-reset").click();
  await expectView(graph, home);
  await expect(graph.locator(".view-reset")).toHaveCount(0);
});

test("the full screen view fills the screen, and the page is unchanged after it", async ({ page }) => {
  const { graph, home } = await openGraph(page);
  const height = (await graph.boundingBox())!.height;
  const scroll = await page.evaluate(() => window.scrollY);
  await graph.locator(".view-fullscreen").click();
  await expect(graph).toHaveAttribute("data-fullscreen", "");
  const size = await page.evaluate(() => [window.innerWidth, window.innerHeight]);
  await expect
    .poll(async () => {
      const box = (await graph.boundingBox())!;
      return [box.width, box.height];
    })
    .toEqual(size);
  await graph.locator(".view-fullscreen").click();
  await expect(graph).not.toHaveAttribute("data-fullscreen", "");
  await expect.poll(async () => (await graph.boundingBox())!.height).toBe(height);
  await expectView(graph, home);
  expect(await page.evaluate(() => window.scrollY)).toBe(scroll);
});

test.describe("on a phone", () => {
  test.use({ hasTouch: true, isMobile: true, viewport: { height: 760, width: 390 } });

  /** One path per finger. */
  async function touch(page: Page, session: CDPSession, paths: [number, number][][]): Promise<void> {
    const points = (step: number): { id: number; x: number; y: number }[] =>
      paths.map((path, id) => ({ id, x: path[step][0], y: path[step][1] }));
    await session.send("Input.dispatchTouchEvent", { touchPoints: points(0), type: "touchStart" });
    for (let step = 1; step < paths[0].length; step++) {
      await session.send("Input.dispatchTouchEvent", { touchPoints: points(step), type: "touchMove" });
      await page.waitForTimeout(16);
    }
    await session.send("Input.dispatchTouchEvent", { touchPoints: [], type: "touchEnd" });
  }

  const path = (x: number, y: number, dx: number, dy: number): [number, number][] =>
    Array.from({ length: 12 }, (_, step) => [x + dx * step, y + dy * step]);

  test("one finger scrolls the page, two fingers zoom the graph", async ({ page }) => {
    const { graph, home } = await openGraph(page);
    const session = await page.context().newCDPSession(page);
    const before = await page.evaluate(() => window.scrollY);
    let [x, y] = await center(graph);
    await touch(page, session, [path(x, y, 0, -8)]);
    await expect.poll(() => page.evaluate(() => window.scrollY)).toBeGreaterThan(before + 40);
    await expectView(graph, home);

    await page.waitForTimeout(500);
    const scrolled = await page.evaluate(() => window.scrollY);
    [x, y] = await center(graph);
    await touch(page, session, [path(x - 30, y, -4, 0), path(x + 30, y, 4, 0)]);
    await expect.poll(async () => (await view(graph)).zoom).toBeGreaterThan(home.zoom * 1.5);
    expect(await page.evaluate(() => window.scrollY)).toBe(scrolled);
  });
});
