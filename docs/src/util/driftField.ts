/**
 * Diagonal drift field: a background of flowing lines, used by the Open Graph images.
 * Returns a 1200×630 SVG string, lines only, no text. Deterministic: the same `seed` always
 * produces the same field.
 *
 *   const svg = driftField(hashString("api/get-element"));
 */

export interface DriftFieldOptions {
  width?: number;
  height?: number;
  /** Number of lines (≈ density). */
  n?: number;
  /** Mean direction in radians (-π/2 = up, -π/4 ≈ 45°, 0 = right). */
  tilt?: number;
  /** How far a line may wander off the mean before the clamp. */
  spread?: number;
  /** Pixels per integration step. */
  step?: number;
  /** Max steps per line. */
  steps?: number;
  /** Angle clamp: keeps every step strictly up AND right. */
  lo?: number;
  hi?: number;
  /** Number of pink lines. */
  pink?: number;
  gray?: string;
  pinkColor?: string;
  bg?: string;
  grayWidth?: number;
  pinkWidth?: number;
  grayOpacity?: number;
  pinkOpacity?: number;
  /** Radius (px) around the top-left corner within which lines fade out completely. */
  voidRadius?: number;
  /** Extra fade-in distance (px) beyond `voidRadius` until lines are fully visible. */
  voidFade?: number;
  /** Fraction of the width covered by the white overlay at `overlayOpacity` (left side). */
  overlaySolid?: number;
  /** Fraction of the width over which the overlay fans out to transparent, after the solid part. */
  overlayFan?: number;
  overlayOpacity?: number;
}

export function driftField(seed = 1, opts: DriftFieldOptions = {}): string {
  const O = {
    width: 1200,
    height: 630,
    n: 85,
    tilt: -0.62,
    spread: 0.3,
    step: 7.5,
    steps: 250,
    lo: -1.3,
    hi: -0.16,
    pink: 4,
    gray: "#9C9CAE",
    pinkColor: "#FA0A4B",
    bg: "#FFFFFF",
    grayWidth: 1.3,
    pinkWidth: 2.3,
    grayOpacity: 0.56,
    pinkOpacity: 0.92,
    voidRadius: 380,
    voidFade: 420,
    overlaySolid: 0.35,
    overlayFan: 0.15,
    overlayOpacity: 0.85,
    ...opts,
  };
  const W = O.width;
  const Hh = O.height;

  // small deterministic PRNG (xorshift32)
  const rng = (s: number): (() => number) => {
    let state = (s || 1) >>> 0;
    return () => {
      state ^= state << 13;
      state >>>= 0;
      state ^= state >>> 17;
      state ^= state << 5;
      state >>>= 0;
      return state / 4294967296;
    };
  };
  const r = rng(seed);
  // One decimal, not integers: whole-pixel rounding made every line visibly bumpy.
  const R = (v: number): string => v.toFixed(1);

  // angle field: a smooth hash-seeded wobble around the mean tilt, clamped to the up-right quadrant
  // Frequencies are kept in a narrow band, tuned on a field that reads as a calm, nearly straight
  // 40°-ish flow: wide bands gave seeds that bend sharply.
  const a = 0.0023 + r() * 0.0005;
  const b = 0.002 + r() * 0.0004;
  const p1 = r() * 6.283;
  const p2 = r() * 6.283;
  const raw = (x: number, y: number): number =>
    Math.sin(x * a + p1) * 0.6 +
    Math.cos(y * b + p2) * 0.6 +
    Math.sin((x + y) * 0.0008) * 0.4;
  // Centre the wobble on its own average over the card, so every seed flows in about the
  // `tilt` direction and the seed only changes how it bends around it.
  let rawSum = 0;
  let rawCount = 0;
  for (let gx = 0; gx <= W; gx += 40) {
    for (let gy = 0; gy <= Hh; gy += 40) {
      rawSum += raw(gx, gy);
      rawCount++;
    }
  }
  const rawMean = rawSum / rawCount;
  const ang = (x: number, y: number): number =>
    Math.max(O.lo, Math.min(O.hi, O.tilt + (raw(x, y) - rawMean) * O.spread));

  // seed lines along the inflow edges (bottom + left), where an up-right flow enters
  const lines: [number, number][][] = [];
  for (let i = 0; i < O.n; i++) {
    const u = (i + r() * 0.85) / O.n;
    let x: number;
    let y: number;
    if (u < 0.8) {
      x = -300 + (u / 0.8) * (W + 360) + (r() - 0.5) * 22;
      y = Hh + 46 + (r() - 0.5) * 26;
    } else {
      x = -60 + (r() - 0.5) * 26;
      y = Hh + 60 - ((u - 0.8) / 0.2) * (Hh + 190) + (r() - 0.5) * 22;
    }
    const pts: [number, number][] = [[x, y]];
    for (let s = 0; s < O.steps; s++) {
      const t = ang(x, y);
      x += Math.cos(t) * O.step;
      y += Math.sin(t) * O.step;
      if (x > W + 68 || y < -72) break;
      pts.push([x, y]);
    }
    if (pts.length > 6) lines.push(pts);
  }

  // choose the pink lines (spread through the set, hashed)
  const pinkSet = new Set<number>();
  let guard = 0;
  while (pinkSet.size < Math.min(O.pink, lines.length) && guard++ < 400) {
    pinkSet.add(Math.floor(r() * lines.length));
  }

  const paths = lines
    .map((pts, i) => {
      const hot = pinkSet.has(i);
      const d = "M" + pts.map((p) => `${R(p[0])} ${R(p[1])}`).join("L");
      return `<path d="${d}" fill="none" stroke="${hot ? O.pinkColor : O.gray}" stroke-opacity="${hot ? O.pinkOpacity : O.grayOpacity}" stroke-width="${hot ? O.pinkWidth : O.grayWidth}" stroke-linecap="round"/>`;
    })
    .join("");

  // Lines fade out towards the top-left corner (mask), and a white overlay fans out across the
  // left part of the card, where the title sits.
  const fadeStart = O.voidRadius / (O.voidRadius + O.voidFade);
  const solidEnd = O.overlaySolid * W;
  const fanEnd = (O.overlaySolid + O.overlayFan) * W;
  return `<svg viewBox="0 0 ${W} ${Hh}" width="${W}" height="${Hh}" xmlns="http://www.w3.org/2000/svg">
<defs>
<radialGradient id="void" gradientUnits="userSpaceOnUse" cx="0" cy="0" r="${O.voidRadius + O.voidFade}">
<stop offset="0" stop-color="#000"/><stop offset="${fadeStart.toFixed(3)}" stop-color="#000"/><stop offset="1" stop-color="#fff"/>
</radialGradient>
<mask id="m" maskUnits="userSpaceOnUse" x="0" y="0" width="${W}" height="${Hh}"><rect width="${W}" height="${Hh}" fill="url(#void)"/></mask>
<linearGradient id="ov" gradientUnits="userSpaceOnUse" x1="0" y1="0" x2="${R(fanEnd)}" y2="0">
<stop offset="0" stop-color="${O.bg}" stop-opacity="${O.overlayOpacity}"/>
<stop offset="${(solidEnd / fanEnd).toFixed(3)}" stop-color="${O.bg}" stop-opacity="${O.overlayOpacity}"/>
<stop offset="1" stop-color="${O.bg}" stop-opacity="0"/>
</linearGradient>
</defs>
<rect width="${W}" height="${Hh}" fill="${O.bg}"/>
<g mask="url(#m)">${paths}</g>
<rect width="${fanEnd}" height="${Hh}" fill="url(#ov)"/>
</svg>`;
}

/** FNV-1a string hash → a stable seed from any page identifier (slug, path, title…). */
export function hashString(str: string): number {
  let h = 2166136261;
  for (let i = 0; i < str.length; i++) {
    h ^= str.charCodeAt(i);
    h = Math.imul(h, 16777619);
  }
  return h >>> 0;
}
