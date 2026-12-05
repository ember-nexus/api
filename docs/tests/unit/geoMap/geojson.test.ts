import { describe, expect, it } from "vitest";

import {
  GeoJsonError,
  computeBBox,
  normalizeGeoJson,
  parseGeoJson,
} from "../../../src/component/Lit/GeoMap/geojson";

const point = { type: "Point", coordinates: [13.4, 52.5] };
const line = {
  type: "LineString",
  coordinates: [
    [0, 0],
    [10, 5],
  ],
};
const polygon = {
  type: "Polygon",
  coordinates: [
    [
      [0, 0],
      [4, 0],
      [4, 3],
      [0, 0],
    ],
  ],
};

describe("normalizeGeoJson", () => {
  it.each([
    point,
    { type: "Point", coordinates: [13.4, 52.5, 34] },
    {
      type: "MultiPoint",
      coordinates: [
        [0, 0],
        [1, 1],
      ],
    },
    line,
    {
      type: "MultiLineString",
      coordinates: [
        [
          [0, 0],
          [1, 1],
        ],
        [
          [2, 2],
          [3, 3],
        ],
      ],
    },
    polygon,
    { type: "MultiPolygon", coordinates: [polygon.coordinates] },
    { type: "GeometryCollection", geometries: [point, line] },
  ])("wraps the geometry $type into a FeatureCollection", (geometry) => {
    expect(normalizeGeoJson(geometry)).toEqual({
      type: "FeatureCollection",
      features: [{ type: "Feature", geometry, properties: {} }],
    });
  });

  it("keeps a Feature with its properties and id", () => {
    const feature = {
      type: "Feature",
      id: 7,
      geometry: point,
      properties: { name: "Berlin" },
    };
    expect(normalizeGeoJson(feature).features).toEqual([feature]);
  });

  it("accepts features without properties or geometry", () => {
    const result = normalizeGeoJson({ type: "Feature", geometry: null });
    expect(result.features[0]).toEqual({
      type: "Feature",
      geometry: null,
      properties: {},
    });
  });

  it("keeps a FeatureCollection", () => {
    const collection = {
      type: "FeatureCollection",
      features: [
        { type: "Feature", geometry: point, properties: {} },
        { type: "Feature", geometry: polygon, properties: { hl: "query" } },
      ],
    };
    expect(normalizeGeoJson(collection)).toEqual(collection);
  });

  it.each([
    [null, "has to be an object"],
    [[1, 2], "has to be an object"],
    [{ coordinates: [0, 0] }, 'with a "type"'],
    [{ type: "Circle", coordinates: [0, 0] }, 'unknown type "Circle"'],
    [{ type: "Point", coordinates: [0] }, "has to be a position"],
    [{ type: "Point", coordinates: [0, 0, 0, 0] }, "has to be a position"],
    [{ type: "Point", coordinates: ["0", 0] }, "has to be a position"],
    [{ type: "Point", coordinates: [181, 0] }, "out of range"],
    [{ type: "Point", coordinates: [0, -91] }, "out of range"],
    [{ type: "LineString", coordinates: [0, 0] }, "has to be a position"],
    [
      { type: "Polygon", coordinates: [0, 0] },
      "coordinates[0] has to be an array",
    ],
    [{ type: "GeometryCollection" }, "geometries has to be an array"],
    [{ type: "FeatureCollection", features: {} }, "has to be an array"],
    [
      { type: "Feature", geometry: point, properties: [] },
      "properties has to be an object",
    ],
  ])("rejects %j", (input, message) => {
    expect(() => normalizeGeoJson(input)).toThrow(GeoJsonError);
    expect(() => normalizeGeoJson(input)).toThrow(message);
  });

  it("names the path of the invalid part", () => {
    expect(() =>
      normalizeGeoJson({
        type: "FeatureCollection",
        features: [
          { type: "Feature", geometry: point },
          { type: "Point", coordinates: [500, 0] },
        ],
      }),
    ).toThrow("features[1].coordinates is out of range");
  });
});

describe("parseGeoJson", () => {
  it("parses the text of a code block", () => {
    expect(parseGeoJson(`  ${JSON.stringify(point)}\n`).features).toHaveLength(
      1,
    );
  });

  it("reports invalid JSON", () => {
    expect(() => parseGeoJson("{ type: Point }")).toThrow("not valid JSON");
  });
});

describe("computeBBox", () => {
  const bbox = (geometry: unknown): unknown =>
    computeBBox(normalizeGeoJson(geometry));

  it.each([
    [point, [13.4, 52.5, 13.4, 52.5]],
    [{ type: "Point", coordinates: [1, 2, 300] }, [1, 2, 1, 2]],
    [
      {
        type: "MultiPoint",
        coordinates: [
          [0, 0],
          [-3, 4],
        ],
      },
      [-3, 0, 0, 4],
    ],
    [line, [0, 0, 10, 5]],
    [
      {
        type: "MultiLineString",
        coordinates: [
          [
            [0, 0],
            [1, 1],
          ],
          [
            [-5, -2],
            [3, 3],
          ],
        ],
      },
      [-5, -2, 3, 3],
    ],
    [polygon, [0, 0, 4, 3]],
    [
      {
        type: "MultiPolygon",
        coordinates: [
          polygon.coordinates,
          [
            [
              [-10, -10],
              [-9, -10],
              [-9, -9],
              [-10, -10],
            ],
          ],
        ],
      },
      [-10, -10, 4, 3],
    ],
    [
      { type: "GeometryCollection", geometries: [point, line] },
      [0, 0, 13.4, 52.5],
    ],
  ])("covers %j", (geometry, expected) => {
    expect(bbox(geometry)).toEqual(expected);
  });

  it("covers all features of a collection", () => {
    expect(
      computeBBox(
        normalizeGeoJson({
          type: "FeatureCollection",
          features: [
            { type: "Feature", geometry: point, properties: {} },
            {
              type: "Feature",
              geometry: { type: "Point", coordinates: [-1, -1] },
              properties: {},
            },
            { type: "Feature", geometry: null, properties: {} },
          ],
        }),
      ),
    ).toEqual([-1, -1, 13.4, 52.5]);
  });

  it("is null without positions", () => {
    expect(computeBBox({ type: "FeatureCollection", features: [] })).toBeNull();
    expect(bbox({ type: "GeometryCollection", geometries: [] })).toBeNull();
  });

  it("takes the short way across the antimeridian, with an east longitude beyond 180", () => {
    expect(
      bbox({
        type: "MultiPoint",
        coordinates: [
          [170, 0],
          [-170, 10],
        ],
      }),
    ).toEqual([170, 0, 190, 10]);
    expect(
      bbox({
        type: "LineString",
        coordinates: [
          [179, -5],
          [-179, 5],
          [-175, 0],
        ],
      }),
    ).toEqual([179, -5, 185, 5]);
  });

  it("does not cross the antimeridian when the way around 0 is shorter", () => {
    expect(
      bbox({
        type: "MultiPoint",
        coordinates: [
          [-80, 0],
          [80, 0],
        ],
      }),
    ).toEqual([-80, 0, 80, 0]);
    // 200 degrees around 0, 160 across the antimeridian
    expect(
      bbox({
        type: "MultiPoint",
        coordinates: [
          [-100, 0],
          [100, 0],
        ],
      }),
    ).toEqual([100, 0, 260, 0]);
  });

  it("treats 180 and -180 as the same meridian", () => {
    expect(
      bbox({
        type: "MultiPoint",
        coordinates: [
          [180, 0],
          [-180, 1],
        ],
      }),
    ).toEqual([-180, 0, -180, 1]);
  });
});
