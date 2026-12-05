import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { createHash } from "node:crypto";
import { afterEach, describe, expect, it } from "vitest";

// @ts-expect-error -- plain JavaScript build script without types
import { verify } from "../../../scripts/build-basemap.mjs";

const dirs: string[] = [];

/** A complete basemap folder as the build script writes it, with a fake PMTiles file of the given size. */
function basemap(pmtilesBytes = 8_200_000): {
  dir: string;
  metadata: Record<string, any>;
} {
  const dir = mkdtempSync(join(tmpdir(), "basemap-test-"));
  dirs.push(dir);
  const content = Buffer.alloc(pmtilesBytes, 1);
  writeFileSync(join(dir, "basemap.pmtiles"), content);
  for (const font of ["noto_sans_regular", "noto_sans_bold"]) {
    mkdirSync(join(dir, "glyphs-3.0.1", font), { recursive: true });
    for (const range of [
      "0-255",
      "256-511",
      "512-767",
      "768-1023",
      "1024-1279",
      "7680-7935",
      "8192-8447",
    ]) {
      writeFileSync(join(dir, "glyphs-3.0.1", font, `${range}.pbf`), "");
    }
  }
  mkdirSync(join(dir, "sprites-9.1.3"));
  for (const file of ["base.json", "base.png", "base@2x.json", "base@2x.png"]) {
    writeFileSync(join(dir, "sprites-9.1.3", file), "");
  }
  const metadata = {
    pmtiles: {
      file: "basemap.pmtiles",
      sha256: createHash("sha256").update(content).digest("hex"),
      maxZoom: 8,
      worldMaxZoom: 5,
      compression: "gzip",
      buildDate: "2026-12-01T00:00:00.000Z",
    },
    glyphs: { version: "3.0.1", path: "glyphs-3.0.1" },
    sprites: { version: "9.1.3", path: "sprites-9.1.3", id: "base" },
  };
  return { dir, metadata };
}

afterEach(() => {
  for (const dir of dirs.splice(0))
    rmSync(dir, { recursive: true, force: true });
});

describe("verify (scripts/build-basemap.mjs)", () => {
  it("accepts a complete basemap", () => {
    const { dir, metadata } = basemap();
    expect(verify(metadata, dir)).toEqual([]);
  });

  it("rejects missing or unparsable metadata", () => {
    expect(verify(null)).toEqual(["basemap.json is missing or not valid JSON"]);
  });

  it("rejects a PMTiles file which is too small, changed or missing", () => {
    const small = basemap(1000);
    expect(verify(small.metadata, small.dir)).toEqual([
      "basemap.pmtiles has only 1000 bytes",
    ]);

    const changed = basemap();
    writeFileSync(
      join(changed.dir, "basemap.pmtiles"),
      Buffer.alloc(8_200_000, 2),
    );
    expect(verify(changed.metadata, changed.dir)).toEqual([
      "basemap.pmtiles does not match its sha256",
    ]);

    const missing = basemap();
    rmSync(join(missing.dir, "basemap.pmtiles"));
    expect(verify(missing.metadata, missing.dir)).toEqual([
      "basemap.pmtiles is missing",
    ]);
  });

  it("rejects an invalid build date, other zoom levels and other compressions", () => {
    const { dir, metadata } = basemap();
    metadata.pmtiles.buildDate = "yesterday";
    metadata.pmtiles.maxZoom = 6;
    metadata.pmtiles.compression = "brotli";
    expect(verify(metadata, dir)).toEqual([
      "basemap.json has no valid build date",
      "the PMTiles file has zoom levels 0-5 and 0-6",
      "the PMTiles file is not gzip compressed",
    ]);
  });

  it("rejects glyphs and sprites of other versions or with missing files", () => {
    const { dir, metadata } = basemap();
    rmSync(join(dir, "glyphs-3.0.1", "noto_sans_bold", "0-255.pbf"));
    metadata.sprites.version = "9.0.0";
    expect(verify(metadata, dir)).toEqual([
      "glyphs noto_sans_bold/0-255 are missing",
      "sprites are not version 9.1.3",
    ]);
  });
});
