// <en-geo-map> in a real browser: it renders on a docs page, the fit button changes the view, a theme switch keeps the
// data layers, and with tiles.versatiles.org blocked the bundled zoom levels 0-5 are used, without errors.
//
// The browser of the tests resolves no external host (playwright.config.ts), so tiles.versatiles.org is unreachable
// unless a test answers its requests: `mockRemote` answers every tile with 404 ("no tile here"), which keeps the maps
// on the remote source.
import { type ConsoleMessage, type Page, expect, test } from "@playwright/test";

const PAGE = "/geo-map";
const SEARCH_PAGE =
  "/reference/search/elasticsearch-query-dsl-mixin/geospatial-search";
const DATA_LAYERS = [
  "en-geo-fill",
  "en-geo-outline",
  "en-geo-line",
  "en-geo-point",
];

function collectErrors(page: Page): string[] {
  const errors: string[] = [];
  page.on("pageerror", (error) => errors.push(error.message));
  page.on("console", (message: ConsoleMessage) => {
    if (message.type() !== "error") return;
    // failed requests to other hosts (blocked or mocked, see above) are expected, as in page-health.spec.ts
    const url = message.location().url;
    if (url && new URL(url).origin !== new URL(page.url()).origin) return;
    errors.push(message.text());
  });
  return errors;
}

/** Answers requests to tiles.versatiles.org; returns the requested URLs. */
async function mockRemote(page: Page): Promise<string[]> {
  const urls: string[] = [];
  await page.route("https://tiles.versatiles.org/**", (route) => {
    urls.push(route.request().url());
    return route.fulfill({
      status: 404,
      headers: { "Access-Control-Allow-Origin": "*" },
      body: "",
    });
  });
  return urls;
}

/** Waits until the nth map on the page has loaded its style and tiles. */
async function waitForMap(page: Page, index = 0): Promise<void> {
  const map = page.locator("en-geo-map").nth(index);
  await map.scrollIntoViewIfNeeded();
  await expect(map).toHaveAttribute("data-state", "ready", { timeout: 30_000 });
  await page.waitForFunction(
    (i) => {
      const element = document.querySelectorAll("en-geo-map")[i] as unknown as {
        map: { loaded(): boolean; areTilesLoaded(): boolean } | null;
      };
      return element.map?.loaded() && element.map.areTilesLoaded();
    },
    index,
    { timeout: 30_000 },
  );
}

function mapState(
  page: Page,
  index = 0,
): Promise<{
  zoom: number;
  center: [number, number];
  layers: string[];
  sources: string[];
}> {
  return page.evaluate((i) => {
    const element = document.querySelectorAll("en-geo-map")[i] as unknown as {
      map: {
        getZoom(): number;
        getCenter(): { lng: number; lat: number };
        getStyle(): {
          layers: { id: string }[];
          sources: Record<string, unknown>;
        };
      };
    };
    const style = element.map.getStyle();
    const center = element.map.getCenter();
    return {
      zoom: element.map.getZoom(),
      center: [center.lng, center.lat] as [number, number],
      layers: style.layers.map((layer) => layer.id),
      sources: Object.keys(style.sources),
    };
  }, index);
}

test("a map renders the GeoJSON on the basemap, with tiles from tiles.versatiles.org", async ({
  page,
}) => {
  const errors = collectErrors(page);
  const remote = await mockRemote(page);
  const local: string[] = [];
  page.on("request", (request) => {
    if (request.url().endsWith(".pmtiles")) local.push(request.url());
  });
  await page.goto(PAGE);
  await waitForMap(page);
  const state = await mapState(page);
  expect(state.sources).toEqual(
    expect.arrayContaining(["versatiles-shortbread", "en-geo-data"]),
  );
  expect(state.layers).toEqual(expect.arrayContaining(DATA_LAYERS));
  // a single point is not shown closer than max-zoom
  expect(state.zoom).toBeLessThanOrEqual(12);
  expect(state.center[0]).toBeCloseTo(13.3777, 2);
  expect(remote.some((url) => url.includes("/tiles/osm/"))).toBe(true);
  // the bundled file is only the fallback
  expect(local).toEqual([]);
  expect(errors).toEqual([]);
});

test("MapLibre is only loaded on pages with a map", async ({ page }) => {
  const requests: string[] = [];
  page.on("request", (request) => requests.push(request.url()));
  await page.goto("/reference/formats-and-languages/geojson", {
    waitUntil: "networkidle",
  });
  expect(
    requests.filter((url) =>
      /\/(runtime|maplibre-gl-worker)\.[^/]*\.m?js|basemap|versatiles/.test(
        url,
      ),
    ),
  ).toEqual([]);
});

test("the fit button restores the view of all features", async ({ page }) => {
  await mockRemote(page);
  await page.goto(PAGE);
  await waitForMap(page);
  const initial = await mapState(page);
  await page.evaluate(() => {
    const element = document.querySelector("en-geo-map") as unknown as {
      map: { jumpTo(options: object): void };
    };
    element.map.jumpTo({ center: [0, 0], zoom: 2 });
  });
  expect((await mapState(page)).zoom).toBeCloseTo(2, 1);
  await page.locator("en-geo-map").first().locator(".en-geo-fit").click();
  await expect
    .poll(async () => (await mapState(page)).zoom, { timeout: 5000 })
    .toBeCloseTo(initial.zoom, 0);
  expect((await mapState(page)).center[0]).toBeCloseTo(initial.center[0], 2);
});

test("switching between light and dark mode keeps the data layers", async ({
  page,
}) => {
  const errors = collectErrors(page);
  await mockRemote(page);
  await page.emulateMedia({ colorScheme: "light" });
  await page.goto(PAGE);
  await waitForMap(page);
  const colorOf = (): Promise<string> =>
    page.evaluate(() => {
      const element = document.querySelector("en-geo-map") as unknown as {
        map: { getPaintProperty(layer: string, property: string): unknown };
      };
      return JSON.stringify(
        element.map.getPaintProperty("en-geo-point", "circle-color"),
      );
    });
  const light = await colorOf();

  await page.emulateMedia({ colorScheme: "dark" });
  await expect.poll(colorOf, { timeout: 10_000 }).not.toEqual(light);
  await waitForMap(page);
  const state = await mapState(page);
  expect(state.layers).toEqual(expect.arrayContaining(DATA_LAYERS));
  expect(state.sources).toContain("en-geo-data");
  expect(errors).toEqual([]);
});

test("with tiles.versatiles.org blocked, the bundled zoom levels 0-5 are shown", async ({
  page,
}) => {
  const errors = collectErrors(page);
  await page.route("https://tiles.versatiles.org/**", (route) =>
    route.abort("internetdisconnected"),
  );
  const local: string[] = [];
  page.on("request", (request) => {
    if (request.url().includes("/basemap/")) local.push(request.url());
  });
  await page.goto(PAGE);
  await waitForMap(page);

  // zoom levels 0-5 come from the bundled file, so a view at zoom level 3 has the full detail of the basemap
  await page.evaluate(() => {
    const element = document.querySelector("en-geo-map") as unknown as {
      map: { jumpTo(options: object): void };
    };
    element.map.jumpTo({ zoom: 3 });
  });
  await waitForMap(page);
  const result = await page.evaluate(() => {
    const element = document.querySelector("en-geo-map") as unknown as {
      map: {
        getStyle(): { sources: Record<string, { maxzoom?: number }> };
        querySourceFeatures(source: string, options: object): unknown[];
      };
    };
    return {
      maxzoom: element.map.getStyle().sources["versatiles-shortbread"].maxzoom,
      features: element.map.querySourceFeatures("versatiles-shortbread", {
        sourceLayer: "boundaries",
      }).length,
    };
  });
  expect(result.maxzoom).toBe(8);
  expect(result.features).toBeGreaterThan(0);
  expect(local.some((url) => url.endsWith(".pmtiles"))).toBe(true);
  expect(errors).toEqual([]);
});

test("the recorded distance search shows its results on a map", async ({
  page,
}) => {
  const errors = collectErrors(page);
  await page.goto(SEARCH_PAGE);
  await waitForMap(page);
  const features = await page.evaluate(() => {
    const element = document.querySelector("en-geo-map") as unknown as {
      data: { features: { properties: Record<string, unknown> }[] };
    };
    return element.data.features.map((feature) => feature.properties);
  });
  expect(features[0]).toMatchObject({
    name: "Brandenburg Gate",
    "distance in meters": 3,
  });
  expect(features.at(-1)).toMatchObject({ hl: "query" });
  expect(errors).toEqual([]);
});
