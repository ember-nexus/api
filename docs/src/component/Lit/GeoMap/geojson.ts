// GeoJSON input of the map component: normalization into one FeatureCollection, and its bounding box. No MapLibre
// imports, so that this module is cheap to unit test.

export type Position = number[];

export interface Geometry {
  type: string;
  coordinates?: unknown;
  geometries?: Geometry[];
}

export interface Feature {
  type: "Feature";
  geometry: Geometry | null;
  properties: Record<string, unknown> | null;
  id?: number | string;
}

export interface FeatureCollection {
  type: "FeatureCollection";
  features: Feature[];
}

/** [west, south, east, north]; `east` is bigger than 180 if the data crosses the antimeridian. */
export type BBox = [number, number, number, number];

export class GeoJsonError extends Error {
  constructor(message: string) {
    super(message);
    this.name = "GeoJsonError";
  }
}

/** Nesting depth of the coordinates of each geometry type (0 = a single position). */
const COORDINATE_DEPTH: Record<string, number> = {
  Point: 0,
  MultiPoint: 1,
  LineString: 1,
  MultiLineString: 2,
  Polygon: 2,
  MultiPolygon: 3,
};

const isObject = (value: unknown): value is Record<string, unknown> =>
  typeof value === "object" && value !== null && !Array.isArray(value);

function checkPosition(value: unknown, path: string): void {
  if (
    !Array.isArray(value) ||
    value.length < 2 ||
    value.length > 3 ||
    !value.every((n) => typeof n === "number" && Number.isFinite(n))
  ) {
    throw new GeoJsonError(
      `${path} has to be a position: [longitude, latitude] or [longitude, latitude, altitude].`,
    );
  }
  const [lon, lat] = value as number[];
  if (lon < -180 || lon > 180 || lat < -90 || lat > 90) {
    throw new GeoJsonError(
      `${path} is out of range: longitudes are -180 to 180, latitudes -90 to 90.`,
    );
  }
}

function checkCoordinates(value: unknown, depth: number, path: string): void {
  if (depth === 0) {
    checkPosition(value, path);
    return;
  }
  if (!Array.isArray(value)) {
    throw new GeoJsonError(`${path} has to be an array.`);
  }
  value.forEach((item, i) =>
    checkCoordinates(item, depth - 1, `${path}[${i}]`),
  );
}

function checkGeometry(value: unknown, path: string): Geometry {
  if (!isObject(value) || typeof value.type !== "string") {
    throw new GeoJsonError(
      `${path} has to be a GeoJSON geometry with a "type".`,
    );
  }
  if (value.type === "GeometryCollection") {
    if (!Array.isArray(value.geometries)) {
      throw new GeoJsonError(`${path}.geometries has to be an array.`);
    }
    value.geometries.forEach((g, i) =>
      checkGeometry(g, `${path}.geometries[${i}]`),
    );
    return value as unknown as Geometry;
  }
  const depth = COORDINATE_DEPTH[value.type];
  if (depth === undefined) {
    throw new GeoJsonError(`${path} has the unknown type "${value.type}".`);
  }
  checkCoordinates(value.coordinates, depth, `${path}.coordinates`);
  return value as unknown as Geometry;
}

function toFeature(value: unknown, path: string): Feature {
  if (!isObject(value)) throw new GeoJsonError(`${path} has to be an object.`);
  if (value.type !== "Feature") {
    return {
      type: "Feature",
      geometry: checkGeometry(value, path),
      properties: {},
    };
  }
  if (
    value.properties !== undefined &&
    value.properties !== null &&
    !isObject(value.properties)
  ) {
    throw new GeoJsonError(`${path}.properties has to be an object or null.`);
  }
  const feature: Feature = {
    type: "Feature",
    geometry:
      value.geometry === null
        ? null
        : checkGeometry(value.geometry, `${path}.geometry`),
    properties: (value.properties as Record<string, unknown> | undefined) ?? {},
  };
  if (typeof value.id === "string" || typeof value.id === "number")
    feature.id = value.id;
  return feature;
}

/**
 * Turns a geometry (including a GeometryCollection), a Feature or a FeatureCollection into a FeatureCollection.
 * Throws a GeoJsonError with a readable message for anything else.
 */
export function normalizeGeoJson(input: unknown): FeatureCollection {
  if (!isObject(input))
    throw new GeoJsonError("The GeoJSON has to be an object.");
  if (input.type === "FeatureCollection") {
    if (!Array.isArray(input.features)) {
      throw new GeoJsonError(
        "features of a FeatureCollection has to be an array.",
      );
    }
    return {
      type: "FeatureCollection",
      features: input.features.map((f, i) => toFeature(f, `features[${i}]`)),
    };
  }
  return {
    type: "FeatureCollection",
    features: [toFeature(input, "geometry")],
  };
}

/** Parses the text of a code block, see normalizeGeoJson. */
export function parseGeoJson(text: string): FeatureCollection {
  let parsed: unknown;
  try {
    parsed = JSON.parse(text);
  } catch (error) {
    throw new GeoJsonError(
      `The GeoJSON is not valid JSON: ${(error as Error).message}`,
    );
  }
  return normalizeGeoJson(parsed);
}

function collectPositions(geometry: Geometry | null, out: Position[]): void {
  if (!geometry) return;
  if (geometry.type === "GeometryCollection") {
    for (const g of geometry.geometries ?? []) collectPositions(g, out);
    return;
  }
  const walk = (value: unknown, depth: number): void => {
    if (depth === 0) out.push(value as Position);
    else for (const item of value as unknown[]) walk(item, depth - 1);
  };
  walk(geometry.coordinates, COORDINATE_DEPTH[geometry.type] ?? 0);
}

/**
 * The bounding box of all features, or null if there are no positions. Altitudes are ignored.
 *
 * Longitudes are treated as points on a circle: the box spans the shortest arc which contains all of them. Data on
 * both sides of the antimeridian, e.g. at 170 and -170, gets the box [170, s, 190, n] (20 degrees wide) instead of
 * [-170, s, 170, n] (340 degrees); MapLibre's fitBounds accepts longitudes beyond 180. Only the positions count, so
 * a line from 170 to -170 has the same box, although MapLibre draws GeoJSON lines the long way around unless they
 * are split at the antimeridian (as RFC 7946 recommends).
 */
export function computeBBox(collection: FeatureCollection): BBox | null {
  const positions: Position[] = [];
  for (const feature of collection.features)
    collectPositions(feature.geometry, positions);
  if (positions.length === 0) return null;

  let south = Infinity;
  let north = -Infinity;
  for (const [, lat] of positions) {
    south = Math.min(south, lat);
    north = Math.max(north, lat);
  }

  const lons = [
    ...new Set(positions.map(([lon]) => (lon === 180 ? -180 : lon))),
  ].sort((a, b) => a - b);
  // the largest gap between neighboring longitudes, including the one across the antimeridian, is left out
  let gap = lons[0] + 360 - lons[lons.length - 1];
  let west = lons[0];
  let east = lons[lons.length - 1];
  for (let i = 1; i < lons.length; i++) {
    const g = lons[i] - lons[i - 1];
    if (g > gap) {
      gap = g;
      west = lons[i];
      east = lons[i - 1] + 360;
    }
  }
  if (east - west >= 360) east = west + 360;
  return [west, south, east, north];
}
