// The heavy part of the map component, loaded with a dynamic import when the first map scrolls into view: MapLibre,
// its CSS, pmtiles, the style generator, and the protocols which route tile and glyph requests (basemapSource.ts).
// Shared by all maps of a page.

import * as maplibregl from "maplibre-gl";
import maplibreWorkerUrl from "maplibre-gl/dist/maplibre-gl-worker.mjs?url";
import maplibreCss from "maplibre-gl/dist/maplibre-gl.css?inline";
// MapLibre 6 loads its worker from a file of its own (self-contained), which the bundler copies as an asset
import { PMTiles } from "pmtiles";

import {
  type BasemapMetadata,
  BasemapSource,
  REMOTE_TILES,
  loadGlyphs,
  parseGlyphUrl,
  parseTileUrl,
  remoteTileFetcher,
} from "./basemapSource.ts";

export interface Runtime {
  maplibregl: typeof maplibregl;
  css: string;
  metadata: BasemapMetadata | null;
  source: BasemapSource;
}

async function loadMetadata(): Promise<BasemapMetadata | null> {
  try {
    const response = await fetch("/basemap/basemap.json");
    return response.ok ? ((await response.json()) as BasemapMetadata) : null;
  } catch {
    return null;
  }
}

async function createRuntime(): Promise<Runtime> {
  maplibregl.setWorkerUrl(maplibreWorkerUrl);
  const metadata = await loadMetadata();
  const pmtiles = metadata
    ? new PMTiles(`/basemap/${metadata.pmtiles.file}`)
    : null;
  const source = new BasemapSource({
    remote: remoteTileFetcher(REMOTE_TILES),
    local: pmtiles
      ? async (z, x, y, signal): Promise<ArrayBuffer | null> =>
          (await pmtiles.getZxy(z, x, y, signal))?.data ?? null
      : undefined,
    localMaxZoom: metadata?.pmtiles.maxZoom ?? 0,
  });

  maplibregl.addProtocol("basemap", async (params, abortController) => {
    const tile = parseTileUrl(params.url);
    if (!tile) throw new Error(`invalid tile URL ${params.url}`);
    return {
      data: await source.load(tile.z, tile.x, tile.y, abortController.signal),
    };
  });
  maplibregl.addProtocol("basemap-glyphs", async (params, abortController) => {
    const glyphs = parseGlyphUrl(params.url);
    if (!glyphs) throw new Error(`invalid glyph URL ${params.url}`);
    return {
      data: await loadGlyphs(
        glyphs.fontstack,
        glyphs.range,
        metadata,
        abortController.signal,
      ),
    };
  });

  return { maplibregl, css: maplibreCss, metadata, source };
}

let runtime: Promise<Runtime> | null = null;

export function loadRuntime(): Promise<Runtime> {
  runtime ??= createRuntime();
  return runtime;
}
