// Where the basemap tiles and glyphs come from. Tiles are loaded from tiles.versatiles.org as long as it answers; when
// it can not be reached (offline, server down), zoom levels 0-5 (in Germany 0-8) come from the PMTiles file bundled with the docs
// (scripts/build-basemap.mjs) and the maps switch to a style that overzooms them. No MapLibre imports, so that the
// routing can be unit tested; GeoMap.ts registers it as the protocols `basemap` and `basemap-glyphs`.

export const REMOTE_TILES =
  "https://tiles.versatiles.org/tiles/osm/{z}/{x}/{y}";
export const REMOTE_GLYPHS =
  "https://tiles.versatiles.org/assets/glyphs/{fontstack}/{range}.pbf";
/** Highest zoom level of the remote tileset. */
export const REMOTE_MAX_ZOOM = 14;
/** Remote requests which take longer count as failed, so that a hanging server does not leave the map empty. */
export const REMOTE_TIMEOUT_MS = 6000;

/** Contents of public/basemap/basemap.json, written by scripts/build-basemap.mjs. */
export interface BasemapMetadata {
  pmtiles: { file: string; maxZoom: number; buildDate: string };
  glyphs: { path: string; fonts: string[]; ranges: string[] };
  sprites: { path: string; id: string };
}

export type TileFetcher = (
  z: number,
  x: number,
  y: number,
  signal?: AbortSignal,
) => Promise<ArrayBuffer | null>;

export interface BasemapSourceOptions {
  /** Loads a tile from tiles.versatiles.org; resolves null for "no tile here", throws if the server is unreachable. */
  remote: TileFetcher;
  /** Loads a tile from the bundled PMTiles file, null if it has none; missing if there is no file. */
  local?: TileFetcher;
  /** Highest zoom level of the local file. */
  localMaxZoom: number;
}

export class TileUnavailableError extends Error {}

/**
 * Remote first, local fallback. After the first remote failure the source stays offline for the lifetime of the
 * page (no further timeouts per tile), and the listeners are told once, so that the maps can switch to the style
 * which only uses zoom levels the local file has.
 */
export class BasemapSource {
  private offline = false;
  private listeners = new Set<() => void>();

  constructor(private readonly options: BasemapSourceOptions) {}

  get isOffline(): boolean {
    return this.offline;
  }

  /** Whether zoom levels above `localMaxZoom` can be shown, i.e. the remote server answers. */
  get maxZoom(): number {
    return this.offline && this.options.local
      ? this.options.localMaxZoom
      : REMOTE_MAX_ZOOM;
  }

  onOffline(listener: () => void): () => void {
    this.listeners.add(listener);
    return () => this.listeners.delete(listener);
  }

  private goOffline(): void {
    if (this.offline) return;
    this.offline = true;
    for (const listener of this.listeners) listener();
  }

  private async fromLocal(
    z: number,
    x: number,
    y: number,
    signal?: AbortSignal,
  ): Promise<ArrayBuffer> {
    if (!this.options.local || z > this.options.localMaxZoom) {
      throw new TileUnavailableError(
        `tile ${z}/${x}/${y} is not available offline`,
      );
    }
    const tile = await this.options.local(z, x, y, signal);
    if (tile) return tile;
    // The file has the deeper zoom levels only for a region (Germany). A tile it does not have fails, so that MapLibre
    // loads the parent tile and draws it enlarged, instead of an empty tile; zoom level 0 always exists.
    if (z > 0) {
      throw new TileUnavailableError(
        `tile ${z}/${x}/${y} is not available offline`,
      );
    }
    return new ArrayBuffer(0);
  }

  /** The tile, an empty buffer for "no data", or a TileUnavailableError. */
  async load(
    z: number,
    x: number,
    y: number,
    signal?: AbortSignal,
  ): Promise<ArrayBuffer> {
    if (this.offline) return this.fromLocal(z, x, y, signal);
    try {
      return (await this.options.remote(z, x, y, signal)) ?? new ArrayBuffer(0);
    } catch (error) {
      if (signal?.aborted) throw error;
      this.goOffline();
      return this.fromLocal(z, x, y, signal);
    }
  }
}

/** fetch with a timeout; an aborted request of MapLibre aborts the fetch as well. */
export async function fetchWithTimeout(
  url: string,
  timeoutMs: number,
  signal?: AbortSignal,
): Promise<Response> {
  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), timeoutMs);
  const abort = (): void => controller.abort();
  signal?.addEventListener("abort", abort);
  try {
    return await fetch(url, { signal: controller.signal });
  } finally {
    clearTimeout(timer);
    signal?.removeEventListener("abort", abort);
  }
}

/** A remote fetcher for a `{z}/{x}/{y}` template: 404 and 204 are "no tile here", other errors are failures. */
export function remoteTileFetcher(
  template: string,
  timeoutMs = REMOTE_TIMEOUT_MS,
): TileFetcher {
  return async (z, x, y, signal) => {
    const url = template
      .replace("{z}", String(z))
      .replace("{x}", String(x))
      .replace("{y}", String(y));
    const response = await fetchWithTimeout(url, timeoutMs, signal);
    if (response.status === 404 || response.status === 204) return null;
    if (!response.ok) throw new Error(`${url}: HTTP ${response.status}`);
    return response.arrayBuffer();
  };
}

/**
 * Glyphs: the ranges bundled with the docs come from there, all others from tiles.versatiles.org. A range which can
 * not be loaded is answered with an empty buffer (a valid glyph file without glyphs), so labels lose those characters
 * instead of the map logging errors.
 */
export async function loadGlyphs(
  fontstack: string,
  range: string,
  metadata: BasemapMetadata | null,
  signal?: AbortSignal,
): Promise<ArrayBuffer> {
  const local =
    metadata !== null &&
    metadata.glyphs.fonts.includes(fontstack) &&
    metadata.glyphs.ranges.includes(range);
  const url = local
    ? `/basemap/${metadata.glyphs.path}/${fontstack}/${range}.pbf`
    : REMOTE_GLYPHS.replace("{fontstack}", fontstack).replace("{range}", range);
  try {
    const response = await fetchWithTimeout(url, REMOTE_TIMEOUT_MS, signal);
    return response.ok ? await response.arrayBuffer() : new ArrayBuffer(0);
  } catch (error) {
    if (signal?.aborted) throw error;
    return new ArrayBuffer(0);
  }
}

/** Splits `basemap://{z}/{x}/{y}` and `basemap-glyphs://{fontstack}/{range}` URLs. */
export function parseTileUrl(
  url: string,
): { z: number; x: number; y: number } | null {
  const match = /^basemap:\/\/(\d+)\/(\d+)\/(\d+)$/.exec(url);
  return match
    ? { z: Number(match[1]), x: Number(match[2]), y: Number(match[3]) }
    : null;
}

export function parseGlyphUrl(
  url: string,
): { fontstack: string; range: string } | null {
  const match = /^basemap-glyphs:\/\/([^/]+)\/(\d+-\d+)$/.exec(url);
  return match
    ? { fontstack: decodeURIComponent(match[1]), range: match[2] }
    : null;
}
