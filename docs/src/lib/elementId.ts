// Client-side port of the API's element id type (`src/Type/Uuid.php` in the repository root):
// UUIDsv2a7 with 128 random bits (rand_a 12 + rand_b 60 + rand_c 56) as defined by
// draft-davis-uuidrev-uuid-long-00, encoded as base62sort.
//
// Layout of the 27 raw bytes, big-endian:
//
//   bytes  0..3   encoding block 0x02070007
//   bytes  4..9   unix_ts_ms (48 bit)
//   byte  10..11  version 0x7 + rand_a (12 bit)
//   byte  12..19  variant 0xF + rand_b (60 bit)
//   byte  20..26  rand_c (56 bit)
//
// The base62sort form is the 6 character block followed by the 31 character body, both zero padded.
// Used only by the interactive generator / reader (`src/component/ElementIdTool.astro`); keep the
// rules and error reasons in sync with `Uuid.php` and `InvalidUuidReason.php`.

export const ALPHABET =
  "0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz";
export const BLOCK = 0x02070007n;
export const BLOCK_BASE62 = "02IiNr";
export const BYTE_LENGTH = 27;
export const BASE62_LENGTH = 37;
export const HEX_LENGTH = 60;
export const HEX_LENGTH_WITHOUT_DASHES = 54;
export const BODY_BITS = 184n; // 128 bit "UUID short" part + 56 bit rand_c
export const BODY_BASE62_LENGTH = 31;
export const MAX_TIMESTAMP_MS = 0xffffffffffffn;
/** Custom ids may not be further in the future than this (see the element id reference page). */
export const FUTURE_TOLERANCE_MS = 60_000;

const HEX_PATTERN =
  /^[0-9A-Fa-f]{8}-[0-9A-Fa-f]{8}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{12}-[0-9A-Fa-f]{14}$/;
const LEGACY_V4_PATTERN =
  /^[0-9A-Fa-f]{8}-[0-9A-Fa-f]{4}-4[0-9A-Fa-f]{3}-[89ABab][0-9A-Fa-f]{3}-[0-9A-Fa-f]{12}$/;

export type InvalidElementIdReason =
  | "InvalidCharacter"
  | "InvalidVariant"
  | "InvalidVersion"
  | "LegacyUuidV4"
  | "Overflow"
  | "TimestampOutOfRange"
  | "UnknownFormat"
  | "UnsupportedVariant";

export class InvalidElementIdError extends Error {
  constructor(
    public readonly reason: InvalidElementIdReason,
    message: string,
  ) {
    super(message);
    this.name = "InvalidElementIdError";
  }
}

/** Decoded fields of an element id, in layout order. */
export interface ElementIdFields {
  block: bigint; // 32 bit
  unixTsMs: bigint; // 48 bit
  version: bigint; // 4 bit
  randA: bigint; // 12 bit
  variant: bigint; // 4 bit
  randB: bigint; // 60 bit
  randC: bigint; // 56 bit
}

/** One row of the technical breakdown; `key` doubles as the CSS colour key. */
export interface ElementIdPart {
  key:
    | "block"
    | "rand-a"
    | "rand-b"
    | "rand-c"
    | "timestamp"
    | "variant"
    | "version";
  label: string;
  bits: number;
  value: bigint;
}

const mask = (bits: bigint): bigint => (1n << bits) - 1n;

/** Uppercase hex, zero padded to the field width. */
export const toFieldHex = (value: bigint, bits: number): string =>
  value
    .toString(16)
    .toUpperCase()
    .padStart(Math.ceil(bits / 4), "0");

export class ElementId {
  private constructor(private readonly value: bigint) {}

  // ── Construction ──────────────────────────────────────────────────────

  /** A new id from the current time and 128 random bits (Web Crypto). */
  static generate(timestampMs: number = Date.now()): ElementId {
    const random = new Uint8Array(16);
    crypto.getRandomValues(random);
    return ElementId.fromTimestampAndRandomBytes(timestampMs, random);
  }

  /**
   * Not defined by the draft: keeps the encoding block, version 7 and variant F, every other bit is
   * zero. It is therefore the smallest valid id and still parses as UUIDsv2a7.
   */
  static nil(): ElementId {
    return ElementId.fromTimestampAndRandomBytes(0, new Uint8Array(16));
  }

  static fromTimestampAndRandomBytes(
    timestampMs: number,
    random: Uint8Array,
  ): ElementId {
    const ts = BigInt(timestampMs);
    if (ts < 0n || ts > MAX_TIMESTAMP_MS) {
      throw new InvalidElementIdError(
        "TimestampOutOfRange",
        `Timestamp ${timestampMs} is outside of the 48 bit range.`,
      );
    }
    let r = 0n;
    for (const byte of random) r = (r << 8n) | BigInt(byte);
    // 128 random bits → rand_a (12) | rand_b (60) | rand_c (56)
    const randA = r >> 116n;
    const randB = (r >> 56n) & mask(60n);
    const randC = r & mask(56n);
    return new ElementId(
      ElementId.pack({
        block: BLOCK,
        randA,
        randB,
        randC,
        unixTsMs: ts,
        variant: 0xfn,
        version: 0x7n,
      }),
    );
  }

  /** Parses base62sort or base16 (with or without dashes). Legacy UUIDv4 strings are rejected. */
  static parse(input: string): ElementId {
    const value = input.trim();
    if (value.length === BASE62_LENGTH) return ElementId.fromBase62Sort(value);
    if (
      value.length === HEX_LENGTH ||
      value.length === HEX_LENGTH_WITHOUT_DASHES
    ) {
      return ElementId.fromHex(value);
    }
    if (LEGACY_V4_PATTERN.test(value)) {
      throw new InvalidElementIdError(
        "LegacyUuidV4",
        `'${value}' is a legacy UUIDv4, which is no longer supported.`,
      );
    }
    throw new InvalidElementIdError(
      "UnknownFormat",
      `'${value}' is neither a base62sort (${BASE62_LENGTH} characters) nor a base16 UUIDsv2a7 ` +
        `(${HEX_LENGTH} or ${HEX_LENGTH_WITHOUT_DASHES} characters).`,
    );
  }

  static fromBase62Sort(value: string): ElementId {
    if (!/^[0-9A-Za-z]+$/.test(value)) {
      throw new InvalidElementIdError(
        "InvalidCharacter",
        `'${value}' contains characters outside of the base62 alphabet.`,
      );
    }
    if (!value.startsWith(BLOCK_BASE62)) {
      throw new InvalidElementIdError(
        "UnsupportedVariant",
        `'${value}' does not start with the UUID long encoding block '${BLOCK_BASE62}'.`,
      );
    }
    let body = 0n;
    for (const char of value.slice(BLOCK_BASE62.length))
      body = body * 62n + BigInt(ALPHABET.indexOf(char));
    if (body > mask(BODY_BITS)) {
      throw new InvalidElementIdError(
        "Overflow",
        `'${value}' exceeds the maximum value of a UUIDsv2a7.`,
      );
    }
    return ElementId.validated((BLOCK << BODY_BITS) | body);
  }

  static fromHex(value: string): ElementId {
    let hex = value;
    if (value.length === HEX_LENGTH) {
      if (!HEX_PATTERN.test(value)) {
        throw new InvalidElementIdError(
          "UnknownFormat",
          `'${value}' does not match the base16 format 8-8-4-4-4-12-14.`,
        );
      }
      hex = value.replaceAll("-", "");
    } else if (!/^[0-9A-Fa-f]{54}$/.test(value)) {
      throw new InvalidElementIdError(
        "InvalidCharacter",
        `'${value}' contains non-hexadecimal characters.`,
      );
    }
    return ElementId.validated(BigInt(`0x${hex}`));
  }

  private static validated(value: bigint): ElementId {
    const f = ElementId.unpack(value);
    if (f.block !== BLOCK) {
      throw new InvalidElementIdError(
        "UnsupportedVariant",
        `Unsupported UUID long encoding block 0x${toFieldHex(f.block, 32)}, expected 0x02070007.`,
      );
    }
    if (f.version !== 0x7n) {
      throw new InvalidElementIdError(
        "InvalidVersion",
        `Expected version 7, got ${f.version}.`,
      );
    }
    if (f.variant !== 0xfn) {
      throw new InvalidElementIdError(
        "InvalidVariant",
        `Expected variant 0xF, got 0x${toFieldHex(f.variant, 4)}.`,
      );
    }
    return new ElementId(value);
  }

  // ── Bit packing ───────────────────────────────────────────────────────

  private static pack(f: ElementIdFields): bigint {
    let v = f.block;
    v = (v << 48n) | f.unixTsMs;
    v = (v << 4n) | f.version;
    v = (v << 12n) | f.randA;
    v = (v << 4n) | f.variant;
    v = (v << 60n) | f.randB;
    return (v << 56n) | f.randC;
  }

  private static unpack(v: bigint): ElementIdFields {
    return {
      block: v >> 184n,
      randA: (v >> 120n) & mask(12n),
      randB: (v >> 56n) & mask(60n),
      randC: v & mask(56n),
      unixTsMs: (v >> 136n) & mask(48n),
      variant: (v >> 116n) & mask(4n),
      version: (v >> 132n) & mask(4n),
    };
  }

  // ── Output ────────────────────────────────────────────────────────────

  toBase62Sort(): string {
    let body = this.value & mask(BODY_BITS);
    let out = "";
    while (body > 0n) {
      out = ALPHABET[Number(body % 62n)] + out;
      body /= 62n;
    }
    return BLOCK_BASE62 + out.padStart(BODY_BASE62_LENGTH, "0");
  }

  toHex(): string {
    const hex = this.value
      .toString(16)
      .toUpperCase()
      .padStart(BYTE_LENGTH * 2, "0");
    return [
      hex.slice(0, 8),
      hex.slice(8, 16),
      hex.slice(16, 20),
      hex.slice(20, 24),
      hex.slice(24, 28),
      hex.slice(28, 40),
      hex.slice(40, 54),
    ].join("-");
  }

  toString(): string {
    return this.toBase62Sort();
  }

  fields(): ElementIdFields {
    return ElementId.unpack(this.value);
  }

  parts(): ElementIdPart[] {
    const f = this.fields();
    return [
      {
        bits: 32,
        key: "block",
        label: "UUID Long Encoding Block",
        value: f.block,
      },
      { bits: 48, key: "timestamp", label: "unix_ts_ms", value: f.unixTsMs },
      { bits: 4, key: "version", label: "9562 Version", value: f.version },
      { bits: 12, key: "rand-a", label: "rand_a", value: f.randA },
      { bits: 4, key: "variant", label: "UUID Variant", value: f.variant },
      { bits: 60, key: "rand-b", label: "rand_b", value: f.randB },
      { bits: 56, key: "rand-c", label: "rand_c", value: f.randC },
    ];
  }

  /**
   * The random fields (rand_a, rand_b, rand_c) in layout order, without the fixed version and
   * variant bits: 128 bits, 16 bytes.
   */
  randomParts(): ElementIdPart[] {
    const random = ["rand-a", "rand-b", "rand-c"];
    return this.parts().filter((part) => random.includes(part.key));
  }

  /** `0x` followed by the hex of the random bytes, uppercase, 32 digits. */
  toRandomHex(): string {
    return `0x${this.randomParts()
      .map((part) => toFieldHex(part.value, part.bits))
      .join("")}`;
  }

  timestampMs(): number {
    return Number(this.fields().unixTsMs);
  }

  isNil(): boolean {
    return this.value === ElementId.nil().value;
  }

  /** Whether the API would reject this id as a custom `id` because its timestamp lies in the future. */
  isInFuture(now: number = Date.now()): boolean {
    return this.timestampMs() > now + FUTURE_TOLERANCE_MS;
  }

  // ── Colour mapping ────────────────────────────────────────────────────

  /**
   * Splits the hex form into runs of the same field. Exact: every hex digit is one nibble of a
   * single field. Dashes are attached to no field (`key: null`).
   */
  hexSegments(): { key: ElementIdPart["key"] | null; text: string }[] {
    const nibbleOwner: ElementIdPart["key"][] = [];
    for (const part of this.parts()) {
      for (let i = 0; i < part.bits / 4; i++) nibbleOwner.push(part.key);
    }
    const segments: { key: ElementIdPart["key"] | null; text: string }[] = [];
    let nibble = 0;
    for (const char of this.toHex()) {
      const key = char === "-" ? null : nibbleOwner[nibble++];
      const last = segments.at(-1);
      if (last && last.key === key) last.text += char;
      else segments.push({ key, text: char });
    }
    return segments;
  }

  /**
   * Splits the base62sort form into runs of the same field. The block (6 chars) is exact; every body
   * character carries ~5.95 bits and is attributed to the field it overlaps most.
   */
  base62Segments(): { key: ElementIdPart["key"]; text: string }[] {
    const s = this.toBase62Sort();
    const segments: { key: ElementIdPart["key"]; text: string }[] = [
      { key: "block", text: s.slice(0, BLOCK_BASE62.length) },
    ];
    // field ranges in bits, counted from the least significant bit of the 184 bit body
    const ranges: [ElementIdPart["key"], number, number][] = [
      ["rand-c", 0, 56],
      ["rand-b", 56, 116],
      ["variant", 116, 120],
      ["rand-a", 120, 132],
      ["version", 132, 136],
      ["timestamp", 136, 184],
    ];
    const bitsPerChar = Math.log2(62);
    const body = s.slice(BLOCK_BASE62.length);
    for (let i = 0; i < body.length; i++) {
      const lo = (body.length - 1 - i) * bitsPerChar;
      const hi = lo + bitsPerChar;
      let key: ElementIdPart["key"] = "timestamp"; // leading padding sits above the timestamp
      let best = 0;
      for (const [k, a, b] of ranges) {
        const overlap = Math.min(hi, b) - Math.max(lo, a);
        if (overlap > best) {
          best = overlap;
          key = k;
        }
      }
      const last = segments.at(-1)!;
      if (last.key === key && i > 0) last.text += body[i];
      else segments.push({ key, text: body[i] });
    }
    return segments;
  }
}
