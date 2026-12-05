// Map styles of the map component: the VersaTiles "muted" basemap (light) or "muted-dark", plus the layers which draw
// the GeoJSON of the component.

import { osm } from "@versatiles/style";
import type {
  LayerSpecification,
  SourceSpecification,
  StyleSpecification,
} from "maplibre-gl";

import { type BasemapMetadata, REMOTE_MAX_ZOOM } from "./basemapSource.ts";

export type Scheme = "light" | "dark";

export const BASEMAP_SOURCE = "versatiles-shortbread";
export const DATA_SOURCE = "en-geo-data";
export const DATA_LAYER_PREFIX = "en-geo-";

export const ATTRIBUTION =
  '<a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">© OpenStreetMap contributors</a>, <a href="https://versatiles.org" target="_blank" rel="noopener">VersaTiles</a>';

export interface DataColors {
  fill: string;
  line: string;
  point: string;
  pointStroke: string;
  highlight: string;
}

/** Fallbacks if the CSS custom properties (`--c-geo-*`, colors.css) are missing; readable on both basemaps. */
export const FALLBACK_COLORS: Record<Scheme, DataColors> = {
  light: {
    fill: "#2563eb",
    line: "#1d4ed8",
    point: "#2563eb",
    pointStroke: "#ffffff",
    highlight: "#ff073a",
  },
  dark: {
    fill: "#60a5fa",
    line: "#93c5fd",
    point: "#60a5fa",
    pointStroke: "#111827",
    highlight: "#ff4d6d",
  },
};

export function prefersDark(): boolean {
  return (
    typeof window !== "undefined" &&
    Boolean(window.matchMedia?.("(prefers-color-scheme: dark)").matches)
  );
}

/** Reads the data colors from the CSS custom properties of an element, which inherits them from `:root`. */
export function readDataColors(element: Element, scheme: Scheme): DataColors {
  const style = getComputedStyle(element);
  const read = (name: string, fallback: string): string =>
    style.getPropertyValue(name).trim() || fallback;
  const fallback = FALLBACK_COLORS[scheme];
  return {
    fill: read("--c-geo-fill", fallback.fill),
    line: read("--c-geo-line", fallback.line),
    point: read("--c-geo-point", fallback.point),
    pointStroke: read("--c-geo-point-stroke", fallback.pointStroke),
    highlight: read("--c-geo-highlight", fallback.highlight),
  };
}

/**
 * The basemap. Tiles and glyphs go through the protocols of basemapSource.ts; sprites always come from the docs,
 * glyphs from the docs as far as they are bundled. `maxZoom` is the highest zoom level of the tiles: 14 while
 * tiles.versatiles.org answers, 4 (the bundled file, overzoomed above) when it does not.
 */
export function basemapStyle(
  scheme: Scheme,
  metadata: BasemapMetadata | null,
  maxZoom: number = REMOTE_MAX_ZOOM,
): StyleSpecification {
  const origin = window.location.origin;
  const style = osm({
    theme: scheme === "dark" ? "muted-dark" : "muted",
    text: { language: "en" },
    urls: {
      base: origin,
      osm: "basemap://{z}/{x}/{y}",
      glyphsPattern: "basemap-glyphs://{fontstack}/{range}",
      ...(metadata
        ? {
            sprite: [
              {
                id: metadata.sprites.id,
                url: `${origin}/basemap/${metadata.sprites.path}/base`,
              },
            ],
          }
        : {}),
    },
  });
  const source = style.sources[BASEMAP_SOURCE] as SourceSpecification & {
    maxzoom?: number;
    attribution?: string;
  };
  source.maxzoom = maxZoom;
  source.attribution = ATTRIBUTION;
  // a flat map: the docs show small areas, and the globe would make the fit-to-data view depend on the latitude
  style.projection = { type: "mercator" };
  delete style.sky;
  return style;
}

const isType = (
  type: "Point" | "LineString" | "Polygon",
): ["==", string, string] => ["==", "$type", type];
const highlighted = ["==", ["get", "hl"], "query"];

/**
 * Layers of the GeoJSON: polygons as fill and outline, lines, points as circles. `$type` filters make mixed
 * collections work (it is the type of the part, so MultiPolygons and GeometryCollections are covered). Features with
 * the property `"hl": "query"` (e.g. the position a search started from) are drawn in the highlight color.
 */
export function dataLayers(colors: DataColors): LayerSpecification[] {
  const color = (base: string): unknown => [
    "case",
    highlighted,
    colors.highlight,
    base,
  ];
  return [
    {
      id: `${DATA_LAYER_PREFIX}fill`,
      type: "fill",
      source: DATA_SOURCE,
      filter: isType("Polygon"),
      paint: { "fill-color": color(colors.fill), "fill-opacity": 0.2 },
    },
    {
      id: `${DATA_LAYER_PREFIX}outline`,
      type: "line",
      source: DATA_SOURCE,
      filter: isType("Polygon"),
      paint: { "line-color": color(colors.line), "line-width": 2 },
    },
    {
      id: `${DATA_LAYER_PREFIX}line`,
      type: "line",
      source: DATA_SOURCE,
      filter: isType("LineString"),
      layout: { "line-cap": "round", "line-join": "round" },
      paint: { "line-color": color(colors.line), "line-width": 3 },
    },
    {
      id: `${DATA_LAYER_PREFIX}point`,
      type: "circle",
      source: DATA_SOURCE,
      filter: isType("Point"),
      // highlighted points below the others, so that a query position does not hide a result right next to it
      layout: { "circle-sort-key": ["case", highlighted, 0, 1] },
      paint: {
        "circle-color": color(colors.point),
        "circle-radius": 6,
        "circle-stroke-color": colors.pointStroke,
        "circle-stroke-width": 2,
      },
    },
  ] as LayerSpecification[];
}

/**
 * The style with the data source and layers on top of the basemap. Used for the first style and, as
 * `transformStyle` of `setStyle`, when the theme or the tile source changes: the data source is taken over from the
 * previous style, so the data is not parsed again.
 */
export function withData(
  basemap: StyleSpecification,
  data: SourceSpecification,
  colors: DataColors,
): StyleSpecification {
  return {
    ...basemap,
    sources: { ...basemap.sources, [DATA_SOURCE]: data },
    layers: [...basemap.layers, ...dataLayers(colors)],
  };
}
