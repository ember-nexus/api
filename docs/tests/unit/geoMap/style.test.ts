import { afterEach, describe, expect, it, vi } from "vitest";

import {
  BASEMAP_SOURCE,
  DATA_SOURCE,
  FALLBACK_COLORS,
  basemapStyle,
  dataLayers,
  prefersDark,
  readDataColors,
  withData,
} from "../../../src/component/Lit/GeoMap/style";

const metadata = {
  pmtiles: {
    file: "basemap.pmtiles",
    maxZoom: 4,
    buildDate: "2026-12-01T00:00:00Z",
  },
  glyphs: {
    path: "glyphs-3.0.1",
    fonts: ["noto_sans_regular", "noto_sans_bold"],
    ranges: ["0-255"],
  },
  sprites: { path: "sprites-9.1.3", id: "base" },
};

function stubMatchMedia(dark: boolean): void {
  vi.stubGlobal("window", {
    location: { origin: "https://docs.example" },
    matchMedia: (query: string) => ({
      matches: dark && query === "(prefers-color-scheme: dark)",
    }),
  });
}

afterEach(() => {
  vi.unstubAllGlobals();
});

describe("theme detection", () => {
  it("follows prefers-color-scheme", () => {
    stubMatchMedia(true);
    expect(prefersDark()).toBe(true);
    stubMatchMedia(false);
    expect(prefersDark()).toBe(false);
  });

  it("is light outside of a browser", () => {
    expect(prefersDark()).toBe(false);
  });

  it("reads the data colors from CSS custom properties, with fallbacks", () => {
    vi.stubGlobal("getComputedStyle", () => ({
      getPropertyValue: (name: string) =>
        name === "--c-geo-fill" ? " #123456 " : "",
    }));
    const colors = readDataColors({} as Element, "dark");
    expect(colors.fill).toBe("#123456");
    expect(colors.line).toBe(FALLBACK_COLORS.dark.line);
    expect(colors.highlight).toBe(FALLBACK_COLORS.dark.highlight);
  });
});

describe("basemapStyle", () => {
  it("uses the muted themes, the protocols and the bundled sprites", () => {
    stubMatchMedia(false);
    const light = basemapStyle("light", metadata);
    const dark = basemapStyle("dark", metadata);
    const source = light.sources[BASEMAP_SOURCE] as {
      tiles: string[];
      maxzoom: number;
      attribution: string;
    };
    expect(source.tiles).toEqual(["basemap://{z}/{x}/{y}"]);
    expect(source.maxzoom).toBe(14);
    expect(source.attribution).toContain("OpenStreetMap");
    expect(light.glyphs).toBe("basemap-glyphs://{fontstack}/{range}");
    expect(light.sprite).toEqual([
      { id: "base", url: "https://docs.example/basemap/sprites-9.1.3/base" },
    ]);
    expect(light.projection).toEqual({ type: "mercator" });
    expect(JSON.stringify(light.layers)).not.toEqual(
      JSON.stringify(dark.layers),
    );
  });

  it("limits the tiles to the bundled zoom levels when offline", () => {
    stubMatchMedia(false);
    const source = basemapStyle("light", metadata, 4).sources[
      BASEMAP_SOURCE
    ] as { maxzoom: number };
    expect(source.maxzoom).toBe(4);
  });

  it("only references bundled fonts", () => {
    stubMatchMedia(false);
    const fonts = new Set(
      basemapStyle("light", metadata).layers.flatMap(
        (layer) =>
          ((layer as { layout?: Record<string, unknown> }).layout?.[
            "text-font"
          ] as string[] | undefined) ?? [],
      ),
    );
    expect([...fonts].sort()).toEqual([...metadata.glyphs.fonts].sort());
  });
});

describe("data layers", () => {
  it("draw polygons, lines and points filtered by $type, on top of the basemap", () => {
    stubMatchMedia(false);
    const style = withData(
      basemapStyle("light", metadata),
      { type: "geojson", data: { type: "FeatureCollection", features: [] } },
      FALLBACK_COLORS.light,
    );
    expect(style.sources[DATA_SOURCE]).toBeDefined();
    const ids = style.layers.slice(-4).map((layer) => layer.id);
    expect(ids).toEqual([
      "en-geo-fill",
      "en-geo-outline",
      "en-geo-line",
      "en-geo-point",
    ]);
    expect(
      dataLayers(FALLBACK_COLORS.light).map(
        (layer) => (layer as { filter: unknown }).filter,
      ),
    ).toEqual([
      ["==", "$type", "Polygon"],
      ["==", "$type", "Polygon"],
      ["==", "$type", "LineString"],
      ["==", "$type", "Point"],
    ]);
  });
});
