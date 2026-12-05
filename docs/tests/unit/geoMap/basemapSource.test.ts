import { afterEach, describe, expect, it, vi } from "vitest";

import {
  type BasemapMetadata,
  BasemapSource,
  REMOTE_MAX_ZOOM,
  TileUnavailableError,
  loadGlyphs,
  parseGlyphUrl,
  parseTileUrl,
  remoteTileFetcher,
} from "../../../src/component/Lit/GeoMap/basemapSource";

const buffer = (text: string): ArrayBuffer =>
  new TextEncoder().encode(text).buffer as ArrayBuffer;
const text = (data: ArrayBuffer): string => new TextDecoder().decode(data);

function source(remoteFails: boolean, withLocal = true) {
  const remote = vi.fn(async (z: number, x: number, y: number) => {
    if (remoteFails) throw new TypeError("Failed to fetch");
    return buffer(`remote ${z}/${x}/${y}`);
  });
  const local = vi.fn(async (z: number, x: number, y: number) =>
    buffer(`local ${z}/${x}/${y}`),
  );
  return {
    remote,
    local,
    source: new BasemapSource({
      remote,
      local: withLocal ? local : undefined,
      localMaxZoom: 4,
    }),
  };
}

afterEach(() => {
  vi.unstubAllGlobals();
});

describe("BasemapSource", () => {
  it("loads every zoom level from the remote server while it answers", async () => {
    const { source: s, local } = source(false);
    expect(text(await s.load(2, 1, 1))).toBe("remote 2/1/1");
    expect(text(await s.load(12, 2200, 1343))).toBe("remote 12/2200/1343");
    expect(local).not.toHaveBeenCalled();
    expect(s.isOffline).toBe(false);
    expect(s.maxZoom).toBe(REMOTE_MAX_ZOOM);
  });

  it("answers a missing remote tile with an empty tile", async () => {
    const remote = vi.fn(async () => null);
    const s = new BasemapSource({ remote, localMaxZoom: 4 });
    expect((await s.load(5, 1, 1)).byteLength).toBe(0);
    expect(s.isOffline).toBe(false);
  });

  it("falls back to the local file for zoom levels 0-4 when the remote server fails", async () => {
    const { source: s, remote, local } = source(true);
    const offline = vi.fn();
    s.onOffline(offline);

    expect(text(await s.load(3, 4, 2))).toBe("local 3/4/2");
    expect(s.isOffline).toBe(true);
    expect(s.maxZoom).toBe(4);
    expect(offline).toHaveBeenCalledTimes(1);

    // once offline, the remote server is not asked again and the listeners are not told again
    expect(text(await s.load(4, 8, 5))).toBe("local 4/8/5");
    expect(remote).toHaveBeenCalledTimes(1);
    expect(local).toHaveBeenCalledTimes(2);
    expect(offline).toHaveBeenCalledTimes(1);
  });

  it("can not show zoom levels above 4 offline", async () => {
    const { source: s } = source(true);
    await expect(s.load(5, 17, 10)).rejects.toThrow(TileUnavailableError);
    expect(s.isOffline).toBe(true);
    await expect(s.load(9, 1, 1)).rejects.toThrow("not available offline");
  });

  it("fails for a tile the local file does not have, so that MapLibre uses the parent tile", async () => {
    const s = new BasemapSource({
      remote: async () => {
        throw new Error("down");
      },
      local: async () => null,
      localMaxZoom: 7,
    });
    await expect(s.load(6, 33, 21)).rejects.toThrow(TileUnavailableError);
    expect((await s.load(0, 0, 0)).byteLength).toBe(0);
  });

  it("has nothing offline without a local file", async () => {
    const { source: s } = source(true, false);
    await expect(s.load(0, 0, 0)).rejects.toThrow(TileUnavailableError);
    expect(s.maxZoom).toBe(REMOTE_MAX_ZOOM);
  });

  it("does not go offline when MapLibre aborts a request", async () => {
    const controller = new AbortController();
    const remote = vi.fn(async () => {
      controller.abort();
      throw new DOMException("aborted", "AbortError");
    });
    const s = new BasemapSource({ remote, localMaxZoom: 4 });
    await expect(s.load(3, 1, 1, controller.signal)).rejects.toThrow("aborted");
    expect(s.isOffline).toBe(false);
  });
});

describe("remoteTileFetcher", () => {
  it("fills the template and treats 404 and 204 as no tile", async () => {
    const fetchMock = vi.fn(async (url: string) =>
      url.endsWith("/1/2/3")
        ? new Response("tile")
        : new Response(null, { status: url.endsWith("/4/0/0") ? 204 : 404 }),
    );
    vi.stubGlobal("fetch", fetchMock);
    const fetcher = remoteTileFetcher("https://tiles.example/osm/{z}/{x}/{y}");
    expect(text((await fetcher(1, 2, 3))!)).toBe("tile");
    expect(await fetcher(5, 0, 0)).toBeNull();
    expect(await fetcher(4, 0, 0)).toBeNull();
    expect(fetchMock.mock.calls[0][0]).toBe("https://tiles.example/osm/1/2/3");
  });

  it("fails on server errors and timeouts", async () => {
    vi.stubGlobal(
      "fetch",
      vi.fn(async () => new Response("", { status: 503 })),
    );
    await expect(
      remoteTileFetcher("https://t/{z}/{x}/{y}")(1, 1, 1),
    ).rejects.toThrow("HTTP 503");

    vi.stubGlobal(
      "fetch",
      vi.fn(
        (_url: string, init: RequestInit) =>
          new Promise((_resolve, reject) =>
            init.signal!.addEventListener("abort", () =>
              reject(new Error("timeout")),
            ),
          ),
      ),
    );
    await expect(
      remoteTileFetcher("https://t/{z}/{x}/{y}", 10)(1, 1, 1),
    ).rejects.toThrow("timeout");
  });
});

describe("loadGlyphs", () => {
  const metadata = {
    pmtiles: {
      file: "basemap.pmtiles",
      maxZoom: 4,
      buildDate: "2026-12-01T00:00:00Z",
    },
    glyphs: {
      path: "glyphs-3.0.1",
      fonts: ["noto_sans_regular"],
      ranges: ["0-255"],
    },
    sprites: { path: "sprites-9.1.3", id: "base" },
  } satisfies BasemapMetadata;

  it("loads bundled ranges from the docs and others from tiles.versatiles.org", async () => {
    const fetchMock = vi.fn(async () => new Response("glyphs"));
    vi.stubGlobal("fetch", fetchMock);
    await loadGlyphs("noto_sans_regular", "0-255", metadata);
    await loadGlyphs("noto_sans_regular", "19968-20223", metadata);
    await loadGlyphs("noto_sans_bold", "0-255", null);
    expect(fetchMock.mock.calls.map((call) => (call as unknown[])[0])).toEqual([
      "/basemap/glyphs-3.0.1/noto_sans_regular/0-255.pbf",
      "https://tiles.versatiles.org/assets/glyphs/noto_sans_regular/19968-20223.pbf",
      "https://tiles.versatiles.org/assets/glyphs/noto_sans_bold/0-255.pbf",
    ]);
  });

  it("answers a range which can not be loaded with an empty glyph file", async () => {
    vi.stubGlobal(
      "fetch",
      vi.fn(async () => Promise.reject(new TypeError("offline"))),
    );
    expect(
      (await loadGlyphs("noto_sans_regular", "19968-20223", metadata))
        .byteLength,
    ).toBe(0);
    vi.stubGlobal(
      "fetch",
      vi.fn(async () => new Response("", { status: 404 })),
    );
    expect(
      (await loadGlyphs("noto_sans_regular", "0-255", metadata)).byteLength,
    ).toBe(0);
  });
});

describe("URLs of the protocols", () => {
  it("parses tile URLs", () => {
    expect(parseTileUrl("basemap://4/8/5")).toEqual({ z: 4, x: 8, y: 5 });
    expect(parseTileUrl("basemap://4/8")).toBeNull();
    expect(parseTileUrl("https://tiles.versatiles.org/4/8/5")).toBeNull();
  });

  it("parses glyph URLs", () => {
    expect(parseGlyphUrl("basemap-glyphs://noto_sans_regular/0-255")).toEqual({
      fontstack: "noto_sans_regular",
      range: "0-255",
    });
    expect(
      parseGlyphUrl("basemap-glyphs://Noto%20Sans%2CArial/256-511"),
    ).toEqual({
      fontstack: "Noto Sans,Arial",
      range: "256-511",
    });
    expect(parseGlyphUrl("basemap-glyphs://noto_sans_regular")).toBeNull();
  });
});
