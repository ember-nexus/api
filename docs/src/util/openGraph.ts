/**
 * Open Graph image generator using Satori + Sharp.
 *
 * Produces a 1200×630 PNG for every page type:
 *   - drift-field line background, seeded by the page's slug (see `driftField.ts`)
 *   - section name (pink, uppercase) above the title, on the left
 *   - title (Qanelas Soft, large, black, word-wrap) on a diffuse semi-transparent white backdrop
 *   - "Ember Nexus" label + logo (bottom-right)
 */

import { createHash } from "node:crypto";
import { mkdir, readFile, rename, writeFile } from "node:fs/promises";

import satori, { type SatoriOptions } from "satori";
import sharp from "sharp";

import { driftField, hashString } from "./driftField.ts";

// ---------------------------------------------------------------------------
// Types
// ---------------------------------------------------------------------------

export interface OgData {
  title: string;
  /** Public path without extension, e.g. "api/get-element"; seeds the background. */
  slug: string;
  /** Section label shown above the title (rendered uppercase); omitted when empty. */
  section?: string;
}

// ---------------------------------------------------------------------------
// Font + logo (loaded once, cached at module level)
// ---------------------------------------------------------------------------

// Cache the in-flight *promise*, not the awaited result — assigning it
// synchronously (before the first `await`) means concurrent callers (this
// runs once per page during the build) reuse the same read instead of each
// racing to see a still-null cache and redundantly re-reading the file.
let _fontDataPromise: Promise<ArrayBuffer> | null = null;
let _logoDataUriPromise: Promise<string> | null = null;

function getFontData(): Promise<ArrayBuffer> {
  if (!_fontDataPromise) {
    _fontDataPromise = readFile(
      "./public/fonts/qanelas-soft-custom-semi-bold.woff",
    ).then(
      (buf) =>
        buf.buffer.slice(
          buf.byteOffset,
          buf.byteOffset + buf.byteLength,
        ) as ArrayBuffer,
    );
  }
  return _fontDataPromise;
}

const LOGO_PX = 72;

function getLogoDataUri(): Promise<string> {
  if (!_logoDataUriPromise) {
    _logoDataUriPromise = readFile("./public/logo.svg")
      .then((svgBuf) => sharp(svgBuf).resize(LOGO_PX, LOGO_PX).png().toBuffer())
      .then((pngBuf) => `data:image/png;base64,${pngBuf.toString("base64")}`);
  }
  return _logoDataUriPromise;
}

// ---------------------------------------------------------------------------
// Satori template (plain objects — no JSX/React required)
// ---------------------------------------------------------------------------

/**
 * One Satori node per word, split on real spaces only, so punctuation ("Nexus:") always stays
 * attached to its word. Flex-wrap children are the wrap points, therefore a word must never be
 * split into several children. "Ember Nexus" is kept together as a single unit.
 */
function buildTitleChildren(title: string): unknown[] {
  return title
    .replaceAll("Ember Nexus", "Ember\u00a0Nexus")
    .split(" ")
    .filter((word) => word !== "")
    .map((word) => ({
      type: "span",
      props: { style: { whiteSpace: "nowrap" }, children: word },
    }));
}

function buildTemplate(
  { title, section }: OgData,
  logoDataUri: string,
  backgroundDataUri: string,
): Parameters<typeof satori>[0] {
  return {
    type: "div",
    props: {
      style: {
        width: 1200,
        height: 630,
        boxSizing: "border-box",
        display: "flex",
        flexDirection: "column",
        justifyContent: "space-between",
        backgroundColor: "#ffffff",
        // Drift-field lines. A background (not an absolutely positioned <img>, which
        // Satori paints above its siblings) so all content renders on top of it.
        backgroundImage: `url(${backgroundDataUri})`,
        backgroundSize: "1200px 630px",
        padding: "60px",
        fontFamily: "QanelasSoft",
      },
      children: [
        // ── Left column: section + title, vertically centered ─────
        {
          type: "div",
          props: {
            style: {
              display: "flex",
              flexDirection: "column",
              // card height - 2 × padding - bottom row. Explicit height keeps
              // the bottom row pinned inside the card.
              height: 630 - 2 * 60 - LOGO_PX,
              flexShrink: 0,
              justifyContent: "center",
            },
            children: [
              {
                type: "div",
                props: {
                  style: {
                    display: "flex",
                    flexDirection: "column",
                    width: 700,
                    padding: "8px 0",
                    // Diffuse white halo, so lines crossing behind stay out of the text's way.
                    backgroundColor: "rgba(255, 255, 255, 0.7)",
                    boxShadow: "0 0 50px 45px rgba(255, 255, 255, 0.7)",
                  },
                  children: [
                    ...(section
                      ? [
                          {
                            type: "div",
                            props: {
                              style: {
                                fontSize: 34,
                                fontWeight: 600,
                                letterSpacing: 3,
                                textTransform: "uppercase",
                                color: "#FA0A4B",
                                marginBottom: 14,
                              },
                              children: section,
                            },
                          },
                        ]
                      : []),
                    {
                      type: "div",
                      props: {
                        style: {
                          display: "flex",
                          flexWrap: "wrap",
                          // Satori lays words out as flex items, so the space between them is a gap.
                          columnGap: 18,
                          fontSize: 72,
                          fontWeight: 600,
                          color: "#18181b", // zinc-900
                          lineHeight: 1.2,
                          wordBreak: "break-word",
                        },
                        children: buildTitleChildren(title),
                      },
                    },
                  ],
                },
              },
            ],
          },
        },
        // ── Bottom row: "Ember Nexus" + logo (bottom-right) ───────
        {
          type: "div",
          props: {
            style: {
              display: "flex",
              flexDirection: "row",
              justifyContent: "flex-end",
              alignItems: "center",
              height: LOGO_PX,
              flexShrink: 0,
            },
            children: [
              {
                type: "div",
                props: {
                  style: {
                    display: "flex",
                    flexDirection: "row",
                    alignItems: "center",
                    gap: 16,
                    // Light, small diffuse white backdrop: lighter and tighter than the title's.
                    backgroundColor: "rgba(255, 255, 255, 0.3)",
                    boxShadow: "0 0 24px 18px rgba(255, 255, 255, 0.3)",
                  },
                  children: [
                    {
                      type: "span",
                      props: {
                        style: {
                          fontSize: 36,
                          fontWeight: 600,
                          color: "#18181b",
                        },
                        children: "Ember Nexus",
                      },
                    },
                    {
                      type: "img",
                      props: {
                        src: logoDataUri,
                        width: LOGO_PX,
                        height: LOGO_PX,
                        style: { display: "flex" },
                      },
                    },
                  ],
                },
              },
            ],
          },
        },
      ],
    },
  };
}

// ---------------------------------------------------------------------------
// Public API
// ---------------------------------------------------------------------------

async function renderOgImage(data: OgData): Promise<Buffer> {
  const [fontData, logoDataUri, backgroundDataUri] = await Promise.all([
    getFontData(),
    getLogoDataUri(),
    sharp(Buffer.from(driftField(hashString(data.slug))))
      .png()
      .toBuffer()
      .then((png) => `data:image/png;base64,${png.toString("base64")}`),
  ]);

  const options: SatoriOptions = {
    width: 1200,
    height: 630,
    embedFont: true,
    fonts: [
      {
        name: "QanelasSoft",
        data: fontData,
        weight: 600,
        style: "normal",
      },
    ],
  };

  const svg = await satori(
    buildTemplate(data, logoDataUri, backgroundDataUri),
    options,
  );
  const buffer = await sharp(Buffer.from(svg)).png().toBuffer();
  return buffer;
}

/**
 * Rendering an image takes about half a second, and a build renders more than 200 of them: more than two thirds of
 * the time which Astro needs to render the pages. The images only depend on the title, slug and section of the page and
 * on the files which draw them, so they are cached on disk under a key made of all of these. CI keeps the folder
 * between runs (see .github/actions/cache-docs-og-images); a change of the template or the font changes every key.
 */
const OG_CACHE_DIRECTORY = "./node_modules/.cache/og-images";
const OG_TEMPLATE_FILES = [
  "./src/util/openGraph.ts",
  "./src/util/driftField.ts",
  "./public/fonts/qanelas-soft-custom-semi-bold.woff",
  "./public/logo.svg",
];

let _templateVersionPromise: Promise<string> | null = null;

function getTemplateVersion(): Promise<string> {
  if (!_templateVersionPromise) {
    _templateVersionPromise = Promise.all(
      OG_TEMPLATE_FILES.map((file) => readFile(file)),
    ).then((contents) => {
      const hash = createHash("sha256");
      for (const content of contents) {
        hash.update(content);
      }
      return hash.digest("hex");
    });
  }
  return _templateVersionPromise;
}

async function getCacheFile(data: OgData): Promise<string> {
  const key = createHash("sha256")
    .update(await getTemplateVersion())
    .update(JSON.stringify([data.title, data.slug, data.section ?? ""]))
    .digest("hex");
  return `${OG_CACHE_DIRECTORY}/${key}.png`;
}

export async function generateOgImage(data: OgData): Promise<Buffer> {
  const cacheFile = await getCacheFile(data);
  try {
    return await readFile(cacheFile);
  } catch {
    // not cached yet
  }

  const buffer = await renderOgImage(data);
  try {
    // written under a temporary name first: a build which is killed halfway must not leave a broken image behind
    await mkdir(OG_CACHE_DIRECTORY, { recursive: true });
    const temporaryFile = `${cacheFile}.${process.pid}.tmp`;
    await writeFile(temporaryFile, buffer);
    await rename(temporaryFile, cacheFile);
  } catch {
    // the cache is an optimisation only, e.g. a read-only file system must not fail the build
  }
  return buffer;
}
