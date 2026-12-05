#!/usr/bin/env node
// Builds the local basemap of the map component (`src/component/Lit/GeoMap/`) into `public/basemap/`:
//
// - `basemap-z5-germany-z8.<dataset>.<sha>.pmtiles`: zoom levels 0-5, and 6-8 for Germany, of the VersaTiles OSM tileset (Shortbread schema), cut out of
//   the remote planet file by the `versatiles` CLI, which reads only the tiles it needs (about 25 MB). The map loads its
//   tiles from tiles.versatiles.org and falls back to this file when that server can not be reached.
// - `glyphs-<version>/`: the Latin, Greek and Cyrillic glyph ranges of the two fonts the "muted" style uses.
// - `sprites-<version>/`: the icons of the style.
// - `basemap.json`: what was built from what, read by the map component and checked by CI.
//
// Nothing is rebuilt while the files are complete and match the pinned versions, so the files restored from the CI
// cache are used as they are. Options:
//   --max-age-days <n>  rebuild the PMTiles file if it is older (release builds use 30)
//   --force             rebuild everything
//   --verify            only check the files, fail if they are missing or broken
//   --optional          warn instead of failing if the files can not be built (e.g. offline), used by `pnpm run dev`
//
// Writes `rebuilt=true|false` to $GITHUB_OUTPUT when it is set. Needs Node 20+ and `tar`.

import { execFileSync } from "node:child_process";
import { createHash } from "node:crypto";
import {
  appendFileSync,
  chmodSync,
  cpSync,
  existsSync,
  mkdirSync,
  mkdtempSync,
  readFileSync,
  readdirSync,
  rmSync,
  statSync,
  writeFileSync,
} from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

// Pinned versions. Changing one changes this file, and with it the CI cache key (see
// .github/actions/prepare-docs-basemap), so the next build starts from scratch.
const VERSATILES_CLI = {
  version: "5.17.0",
  sha256: {
    "linux-musl-x86_64": "7d6461272438223505f33d17ce81c65e8f8c885324957dc4dbc39c6500ebfa92",
    "linux-musl-aarch64": "222fbcdeda501878edd1834d22589454f5d7b79b7997aaaf5fb7e1e37c88befa",
    "macos-aarch64": "7a57963226a11de6601910c7fb27a6d79ef944c95d593eb496bd275792fbb38f",
    "macos-x86_64": "e0266375e2c0a64e53766b71f6f829bf159b38be7f492e25208ebcc509219653",
  },
};
const FONTS = {
  version: "3.0.1",
  url: "https://github.com/versatiles-org/versatiles-fonts/releases/download/v3.0.1/noto_sans.tar.gz",
  sha256: "f58be6be2eb3d127b6ff1c90d828b69ff4807d1d88cd13a43930943fda0e334e",
  // the font stacks the "muted" style of @versatiles/style references
  fonts: ["noto_sans_regular", "noto_sans_bold"],
  // Basic Latin to Cyrillic, Latin Extended Additional, General Punctuation; the map component loads other ranges
  // from tiles.versatiles.org, or draws the labels without them when offline
  ranges: ["0-255", "256-511", "512-767", "768-1023", "1024-1279", "7680-7935", "8192-8447"],
};
const SPRITES = {
  version: "9.1.3",
  url: "https://github.com/versatiles-org/versatiles-style/releases/download/v9.1.3/sprites.tar.gz",
  sha256: "f5c7514afe3c64ff9902c358a4b167cb63d3df56d7fecdf1ebc6afe182358c58",
  files: ["base.json", "base.png", "base@2x.json", "base@2x.png"],
};
const TILESET = {
  name: "osm-vector",
  feed: "https://download.versatiles.org/osm-vector/feed.xml",
  // zoom levels of the whole world
  maxZoom: 5,
};
/** More zoom levels for the area of the examples of the docs (Germany, with a ring of tiles around it). */
const REGION = {
  name: "germany",
  bbox: [5.8, 47.2, 15.1, 55.1],
  minZoom: 6,
  maxZoom: 8,
};
/** A PMTiles file of zoom levels 0-5 plus Germany up to 8 is about 25 MB; anything much smaller is broken. */
const MIN_PMTILES_BYTES = 8_000_000;

const docsRoot = join(dirname(fileURLToPath(import.meta.url)), "..");
const outDir = join(docsRoot, "public", "basemap");
const metadataPath = join(outDir, "basemap.json");
const cliCacheDir = join(docsRoot, "node_modules", ".cache", "versatiles", VERSATILES_CLI.version);

function parseArgs(argv) {
  const args = { force: false, verify: false, optional: false, maxAgeDays: null };
  for (let i = 0; i < argv.length; i++) {
    const arg = argv[i];
    if (arg === "--force") args.force = true;
    else if (arg === "--verify") args.verify = true;
    else if (arg === "--optional") args.optional = true;
    else if (arg === "--max-age-days") {
      args.maxAgeDays = Number(argv[++i]);
      if (!Number.isFinite(args.maxAgeDays) || args.maxAgeDays < 0) throw new Error("--max-age-days needs a number");
    } else throw new Error(`unknown argument ${arg}`);
  }
  return args;
}

const log = (message) => console.log(`[basemap] ${message}`);

function sha256(path) {
  return createHash("sha256").update(readFileSync(path)).digest("hex");
}

function readMetadata() {
  if (!existsSync(metadataPath)) return null;
  try {
    return JSON.parse(readFileSync(metadataPath, "utf8"));
  } catch {
    return null;
  }
}

async function download(url, target, expectedSha256) {
  log(`downloading ${url}`);
  const response = await fetch(url);
  if (!response.ok) throw new Error(`${url}: HTTP ${response.status}`);
  writeFileSync(target, Buffer.from(await response.arrayBuffer()));
  if (expectedSha256) {
    const actual = sha256(target);
    if (actual !== expectedSha256) throw new Error(`${url}: sha256 ${actual}, expected ${expectedSha256}`);
  }
}

function cliTarget() {
  const arch = { x64: "x86_64", arm64: "aarch64" }[process.arch];
  const os = { linux: "linux-musl", darwin: "macos" }[process.platform];
  const target = `${os}-${arch}`;
  if (!arch || !os || !VERSATILES_CLI.sha256[target]) {
    throw new Error(`no versatiles CLI for ${process.platform}/${process.arch}`);
  }
  return target;
}

async function versatilesCli(tmp) {
  const binary = join(cliCacheDir, "versatiles");
  if (existsSync(binary)) return binary;
  const target = cliTarget();
  const archive = join(tmp, "versatiles.tar.gz");
  await download(
    `https://github.com/versatiles-org/versatiles-rs/releases/download/v${VERSATILES_CLI.version}/versatiles-${target}.tar.gz`,
    archive,
    VERSATILES_CLI.sha256[target],
  );
  mkdirSync(cliCacheDir, { recursive: true });
  execFileSync("tar", ["-xzf", archive, "-C", cliCacheDir, "versatiles"]);
  chmodSync(binary, 0o755);
  return binary;
}

/** The newest release of the tileset, from the feed of download.versatiles.org. */
async function currentTileset() {
  const response = await fetch(TILESET.feed);
  if (!response.ok) throw new Error(`${TILESET.feed}: HTTP ${response.status}`);
  const feed = await response.text();
  const pattern = new RegExp(`<link>(https://download\\.versatiles\\.org/${TILESET.name}/${TILESET.name}\\.(\\d{8})\\.versatiles)</link>`, "g");
  const releases = [...feed.matchAll(pattern)].map((m) => ({ url: m[1], version: m[2] }));
  if (releases.length === 0) throw new Error(`no release of ${TILESET.name} in ${TILESET.feed}`);
  releases.sort((a, b) => b.version.localeCompare(a.version));
  return releases[0];
}

async function buildPmtiles(tmp) {
  const cli = await versatilesCli(tmp);
  const tileset = await currentTileset();
  const output = join(tmp, "basemap.pmtiles");
  log(
    `converting zoom levels 0-${TILESET.maxZoom} of ${tileset.url}, and ${REGION.minZoom}-${REGION.maxZoom} of ${REGION.name}`,
  );
  // one file: the world up to TILESET.maxZoom, stacked with the region's deeper levels
  const pipeline = join(tmp, "basemap.vpl");
  writeFileSync(
    pipeline,
    `from_stacked [
  from_container filename="${tileset.url}" | filter level_max=${TILESET.maxZoom},
  from_container filename="${tileset.url}" | filter level_min=${REGION.minZoom} level_max=${REGION.maxZoom} bbox=[${REGION.bbox.join(",")}] bbox_border=1
]
`,
  );
  // the tiles of the tileset are brotli compressed, which the pmtiles library of the browser can not decompress
  execFileSync(cli, ["convert", "--compress", "gzip", pipeline, output], {
    stdio: ["ignore", "ignore", "inherit"],
  });
  const hash = sha256(output);
  const file = `basemap-z${TILESET.maxZoom}-${REGION.name}-z${REGION.maxZoom}.${tileset.version}.${hash.slice(0, 12)}.pmtiles`;
  cpSync(output, join(outDir, file));
  for (const old of readdirSync(outDir)) {
    if (old.endsWith(".pmtiles") && old !== file) rmSync(join(outDir, old));
  }
  return {
    file,
    sha256: hash,
    bytes: statSync(output).size,
    // the highest zoom level in the file; outside of the region the file ends at worldMaxZoom
    maxZoom: REGION.maxZoom,
    worldMaxZoom: TILESET.maxZoom,
    region: REGION,
    compression: "gzip",
    buildDate: new Date().toISOString(),
    source: { tileset: TILESET.name, url: tileset.url, version: tileset.version },
    versatilesCli: VERSATILES_CLI.version,
  };
}

async function buildGlyphs(tmp) {
  const archive = join(tmp, "fonts.tar.gz");
  await download(FONTS.url, archive, FONTS.sha256);
  const members = FONTS.fonts.flatMap((font) => FONTS.ranges.map((range) => `${font}/${range}.pbf`));
  const dir = join(outDir, `glyphs-${FONTS.version}`);
  removeVersionedDirs("glyphs-");
  mkdirSync(dir, { recursive: true });
  execFileSync("tar", ["-xzf", archive, "-C", dir, ...members]);
  return { version: FONTS.version, path: `glyphs-${FONTS.version}`, fonts: FONTS.fonts, ranges: FONTS.ranges };
}

async function buildSprites(tmp) {
  const archive = join(tmp, "sprites.tar.gz");
  await download(SPRITES.url, archive, SPRITES.sha256);
  const dir = join(outDir, `sprites-${SPRITES.version}`);
  removeVersionedDirs("sprites-");
  mkdirSync(dir, { recursive: true });
  execFileSync("tar", ["-xzf", archive, "-C", dir, ...SPRITES.files]);
  return { version: SPRITES.version, path: `sprites-${SPRITES.version}`, id: "base" };
}

function removeVersionedDirs(prefix) {
  if (!existsSync(outDir)) return;
  for (const entry of readdirSync(outDir)) {
    if (entry.startsWith(prefix)) rmSync(join(outDir, entry), { recursive: true, force: true });
  }
}

/** Problems of the built files; empty if they are complete. */
export function verify(metadata, dir = outDir) {
  if (!metadata || typeof metadata !== "object") return ["basemap.json is missing or not valid JSON"];
  const problems = [];
  const pmtiles = metadata.pmtiles;
  if (!pmtiles || typeof pmtiles.file !== "string" || typeof pmtiles.sha256 !== "string") {
    problems.push("basemap.json has no pmtiles entry");
  } else {
    const path = join(dir, pmtiles.file);
    if (!existsSync(path)) problems.push(`${pmtiles.file} is missing`);
    else {
      const bytes = statSync(path).size;
      if (bytes < MIN_PMTILES_BYTES) problems.push(`${pmtiles.file} has only ${bytes} bytes`);
      else if (sha256(path) !== pmtiles.sha256) problems.push(`${pmtiles.file} does not match its sha256`);
    }
    if (Number.isNaN(Date.parse(pmtiles.buildDate))) problems.push("basemap.json has no valid build date");
    if (pmtiles.maxZoom !== REGION.maxZoom || pmtiles.worldMaxZoom !== TILESET.maxZoom) {
      problems.push(`the PMTiles file has zoom levels 0-${pmtiles.worldMaxZoom} and 0-${pmtiles.maxZoom}`);
    }
    if (pmtiles.compression !== "gzip") problems.push("the PMTiles file is not gzip compressed");
  }
  const glyphs = metadata.glyphs;
  if (glyphs?.version !== FONTS.version) problems.push(`glyphs are not version ${FONTS.version}`);
  else {
    for (const font of FONTS.fonts) {
      for (const range of FONTS.ranges) {
        if (!existsSync(join(dir, glyphs.path, font, `${range}.pbf`))) problems.push(`glyphs ${font}/${range} are missing`);
      }
    }
  }
  const sprites = metadata.sprites;
  if (sprites?.version !== SPRITES.version) problems.push(`sprites are not version ${SPRITES.version}`);
  else {
    for (const file of SPRITES.files) {
      if (!existsSync(join(dir, sprites.path, file))) problems.push(`sprite ${file} is missing`);
    }
  }
  return problems;
}

function ageInDays(isoDate) {
  return (Date.now() - Date.parse(isoDate)) / 86_400_000;
}

async function main() {
  const args = parseArgs(process.argv.slice(2));
  const existing = readMetadata();

  if (args.verify) {
    const problems = verify(existing);
    if (problems.length > 0) throw new Error(`the basemap is incomplete:\n- ${problems.join("\n- ")}`);
    log(`ok: ${existing.pmtiles.file}, built ${existing.pmtiles.buildDate}`);
    return false;
  }

  const problems = new Set(verify(existing));
  const pmtilesBroken = [...problems].some((p) => /pmtiles|PMTiles|build date|basemap\.json/.test(p));
  const tooOld =
    args.maxAgeDays !== null && existing?.pmtiles?.buildDate && ageInDays(existing.pmtiles.buildDate) > args.maxAgeDays;
  const need = {
    pmtiles: args.force || pmtilesBroken || Boolean(tooOld),
    glyphs: args.force || !existing || [...problems].some((p) => p.startsWith("glyphs")),
    sprites: args.force || !existing || [...problems].some((p) => p.startsWith("sprite")),
  };
  if (!need.pmtiles && !need.glyphs && !need.sprites) {
    log(`up to date: ${existing.pmtiles.file}, built ${existing.pmtiles.buildDate}`);
    return false;
  }
  if (tooOld) log(`the PMTiles file is older than ${args.maxAgeDays} days`);

  mkdirSync(outDir, { recursive: true });
  const tmp = mkdtempSync(join(tmpdir(), "basemap-"));
  try {
    const metadata = {
      pmtiles: need.pmtiles ? await buildPmtiles(tmp) : existing?.pmtiles,
      glyphs: need.glyphs ? await buildGlyphs(tmp) : existing?.glyphs,
      sprites: need.sprites ? await buildSprites(tmp) : existing?.sprites,
    };
    const remaining = verify(metadata);
    if (remaining.length > 0) throw new Error(`the built basemap is incomplete:\n- ${remaining.join("\n- ")}`);
    writeFileSync(metadataPath, `${JSON.stringify(metadata, null, 2)}\n`);
    log(`built ${metadata.pmtiles.file} (${metadata.pmtiles.bytes} bytes)`);
    return true;
  } finally {
    rmSync(tmp, { recursive: true, force: true });
  }
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const optional = process.argv.includes("--optional");
  main()
    .then((rebuilt) => {
      if (process.env.GITHUB_OUTPUT) appendFileSync(process.env.GITHUB_OUTPUT, `rebuilt=${rebuilt}\n`);
    })
    .catch((error) => {
      if (optional) {
        console.warn(`[basemap] skipped, maps fall back to nothing when tiles.versatiles.org is unreachable: ${error.message}`);
        return;
      }
      console.error(`[basemap] ${error.message}`);
      process.exit(1);
    });
}
