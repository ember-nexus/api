package emberexpr

import (
	"encoding/json"
	"math"
	"reflect"
	"strings"
	"testing"
)

// fixtures, as decoded from JSON (as rules and search expressions get them)
const geoFixtures = `{
	"point": {"type": "Point", "coordinates": [5, 5]},
	"point3d": {"type": "Point", "coordinates": [13.4, 52.5, 34.5]},
	"inside": {"type": "Point", "coordinates": [2, 2]},
	"onEdge": {"type": "Point", "coordinates": [0, 5]},
	"outside": {"type": "Point", "coordinates": [15, 5]},
	"multiPoint": {"type": "MultiPoint", "coordinates": [[1, 1], [2, 2], [20, 20]]},
	"multiPoint3d": {"type": "MultiPoint", "coordinates": [[1, 1, 1], [2, 2, 2]]},
	"line": {"type": "LineString", "coordinates": [[-5, 5], [15, 5]]},
	"line3d": {"type": "LineString", "coordinates": [[0, 0, 10], [1, 0, 20]]},
	"innerLine": {"type": "LineString", "coordinates": [[1, 1], [3, 3]]},
	"multiLine": {"type": "MultiLineString", "coordinates": [[[0, 0], [1, 0]], [[0, 1], [1, 1]]]},
	"square": {"type": "Polygon", "coordinates": [[[0, 0], [10, 0], [10, 10], [0, 10], [0, 0]]]},
	"square3d": {"type": "Polygon", "coordinates": [[[0, 0, 1], [10, 0, 1], [10, 10, 1], [0, 10, 1], [0, 0, 1]]]},
	"withHole": {"type": "Polygon", "coordinates": [[[0, 0], [10, 0], [10, 10], [0, 10], [0, 0]], [[4, 4], [6, 4], [6, 6], [4, 6], [4, 4]]]},
	"small": {"type": "Polygon", "coordinates": [[[1, 1], [3, 1], [3, 3], [1, 3], [1, 1]]]},
	"far": {"type": "Polygon", "coordinates": [[[20, 0], [30, 0], [30, 10], [20, 10], [20, 0]]]},
	"overlapping": {"type": "Polygon", "coordinates": [[[5, 5], [15, 5], [15, 15], [5, 15], [5, 5]]]},
	"multiPolygon": {"type": "MultiPolygon", "coordinates": [[[[0, 0], [1, 0], [1, 1], [0, 1], [0, 0]]], [[[2, 2], [3, 2], [3, 3], [2, 3], [2, 2]]]]},
	"multiPolygon3d": {"type": "MultiPolygon", "coordinates": [[[[0, 0, 5], [1, 0, 5], [1, 1, 5], [0, 1, 5], [0, 0, 5]]]]},
	"degree": {"type": "Polygon", "coordinates": [[[0, 0], [1, 0], [1, 1], [0, 1], [0, 0]]]},
	"octant": {"type": "Polygon", "coordinates": [[[0, 0], [90, 0], [0, 90], [0, 0]]]},
	"antimeridianLine": {"type": "LineString", "coordinates": [[179, 0], [-179, 0]]},
	"east": {"type": "Point", "coordinates": [179.5, 0]},
	"west": {"type": "Point", "coordinates": [-179.5, 0]},
	"nearPoleA": {"type": "Point", "coordinates": [0, 89.5]},
	"nearPoleB": {"type": "Point", "coordinates": [180, 89.5]},
	"poleA": {"type": "Point", "coordinates": [0, 90]},
	"poleB": {"type": "Point", "coordinates": [90, 90]},
	"bounds": {"type": "Polygon", "coordinates": [[[-180, -90], [180, -90], [180, 90], [-180, 90], [-180, -90]]]},
	"lonTooBig": {"type": "Point", "coordinates": [180.0001, 0]},
	"latTooSmall": {"type": "Point", "coordinates": [0, -90.5]},
	"unclosed": {"type": "Polygon", "coordinates": [[[0, 0], [1, 0], [1, 1], [0, 1]]]},
	"shortRing": {"type": "Polygon", "coordinates": [[[0, 0], [1, 0], [0, 0]]]},
	"bowtie": {"type": "Polygon", "coordinates": [[[0, 0], [1, 1], [1, 0], [0, 1], [0, 0]]]},
	"shortLine": {"type": "LineString", "coordinates": [[0, 0]]},
	"repeatedLine": {"type": "LineString", "coordinates": [[0, 0], [0, 0]]},
	"mixedDims": {"type": "LineString", "coordinates": [[0, 0], [1, 1, 1]]},
	"fourNumbers": {"type": "Point", "coordinates": [0, 0, 0, 0]},
	"collection": {"type": "GeometryCollection", "geometries": []},
	"noCoordinates": {"type": "Point"},
	"stringCoordinates": {"type": "Point", "coordinates": ["1", "2"]},
	"emptyMulti": {"type": "MultiPoint", "coordinates": []},
	"overlappingMulti": {"type": "MultiPolygon", "coordinates": [[[[0, 0], [2, 0], [2, 2], [0, 2], [0, 0]]], [[[1, 1], [3, 1], [3, 3], [1, 3], [1, 1]]]]}
}`

func geoEnv(t *testing.T) map[string]any {
	t.Helper()
	var env map[string]any
	if err := DecodeJSON([]byte(geoFixtures), &env, false); err != nil {
		t.Fatal(err)
	}
	return NormalizeParameters(env)
}

func runGeo(t *testing.T, expression string, env map[string]any, settings Settings) (any, error) {
	t.Helper()
	program, err := Compile(expression, env, Options(settings)...)
	if err != nil {
		return nil, err
	}
	return Run(program, env)
}

func mustGeo(t *testing.T, expression string) any {
	t.Helper()
	result, err := runGeo(t, expression, geoEnv(t), DefaultSettings())
	if err != nil {
		t.Fatalf("%s: %v", expression, err)
	}
	return result
}

func assertJSON(t *testing.T, expression string, want string) {
	t.Helper()
	got, err := json.Marshal(mustGeo(t, expression))
	if err != nil {
		t.Fatal(err)
	}
	if string(got) != want {
		t.Errorf("%s = %s, want %s", expression, got, want)
	}
}

func assertNear(t *testing.T, expression string, want, relativeTolerance float64) {
	t.Helper()
	got, ok := mustGeo(t, expression).(float64)
	if !ok {
		t.Fatalf("%s did not return a float", expression)
	}
	if math.Abs(got-want) > math.Abs(want)*relativeTolerance+1e-9 {
		t.Errorf("%s = %v, want %v (±%v)", expression, got, want, relativeTolerance)
	}
}

const metersPerDegree = EarthRadius * math.Pi / 180

// degreesBetween is the haversine formula, independent of the vector based implementation.
func degreesBetween(lon1, lat1, lon2, lat2 float64) float64 {
	r := math.Pi / 180
	h := math.Pow(math.Sin((lat2-lat1)*r/2), 2) + math.Cos(lat1*r)*math.Cos(lat2*r)*math.Pow(math.Sin((lon2-lon1)*r/2), 2)
	return 2 * math.Asin(math.Sqrt(h)) / r
}

func TestGeoAllTypes(t *testing.T) {
	cases := []struct {
		name, typ, wkt, bbox, length string
	}{
		{"point", "Point", "POINT (5 5)", "[5,5,5,5]", "0"},
		{"point3d", "Point", "POINT Z (13.4 52.5 34.5)", "[13.4,52.5,13.4,52.5]", "0"},
		{"multiPoint", "MultiPoint", "MULTIPOINT ((1 1), (2 2), (20 20))", "[1,1,20,20]", "0"},
		{"multiPoint3d", "MultiPoint", "MULTIPOINT Z ((1 1 1), (2 2 2))", "[1,1,2,2]", "0"},
		{"line", "LineString", "LINESTRING (-5 5, 15 5)", "[-5,5,15,5]", ""},
		{"line3d", "LineString", "LINESTRING Z (0 0 10, 1 0 20)", "[0,0,1,0]", ""},
		{"multiLine", "MultiLineString", "MULTILINESTRING ((0 0, 1 0), (0 1, 1 1))", "[0,0,1,1]", ""},
		{"square", "Polygon", "POLYGON ((0 0, 10 0, 10 10, 0 10, 0 0))", "[0,0,10,10]", ""},
		{"square3d", "Polygon", "POLYGON Z ((0 0 1, 10 0 1, 10 10 1, 0 10 1, 0 0 1))", "[0,0,10,10]", ""},
		{"withHole", "Polygon", "POLYGON ((0 0, 10 0, 10 10, 0 10, 0 0), (4 4, 6 4, 6 6, 4 6, 4 4))", "[0,0,10,10]", ""},
		{"multiPolygon", "MultiPolygon", "MULTIPOLYGON (((0 0, 1 0, 1 1, 0 1, 0 0)), ((2 2, 3 2, 3 3, 2 3, 2 2)))", "[0,0,3,3]", ""},
		{"multiPolygon3d", "MultiPolygon", "MULTIPOLYGON Z (((0 0 5, 1 0 5, 1 1 5, 0 1 5, 0 0 5)))", "[0,0,1,1]", ""},
	}
	for _, c := range cases {
		t.Run(c.name, func(t *testing.T) {
			assertJSON(t, "geoType("+c.name+")", `"`+c.typ+`"`)
			assertJSON(t, "geoToWkt("+c.name+")", `"`+c.wkt+`"`)
			assertJSON(t, "geoBbox("+c.name+")", c.bbox)
			assertJSON(t, "geoIsValid("+c.name+")", "true")
			// WKT round trip keeps the geometry
			assertJSON(t, "geoToWkt(geoFromWkt(geoToWkt("+c.name+")))", `"`+c.wkt+`"`)
			if c.length == "0" {
				assertJSON(t, "geoLength("+c.name+")", "0")
			}
			if !strings.Contains(c.typ, "Polygon") {
				assertJSON(t, "geoArea("+c.name+")", "0")
			}
			if _, err := runGeo(t, "geoCentroid("+c.name+")", geoEnv(t), DefaultSettings()); err != nil {
				t.Error(err)
			}
		})
	}
}

func TestGeoPointAccessors(t *testing.T) {
	assertJSON(t, "geoPoint(13.4, 52.5)", `{"coordinates":[13.4,52.5],"type":"Point"}`)
	assertJSON(t, "geoPoint(13, 52, 100)", `{"coordinates":[13,52,100],"type":"Point"}`)
	assertJSON(t, "geoLon(point3d)", "13.4")
	assertJSON(t, "geoLat(point3d)", "52.5")
	assertJSON(t, "geoAlt(point3d)", "34.5")
	assertJSON(t, "geoLon(geoPoint(-180, 90))", "-180")
	assertJSON(t, "geoCentroid(square)", `{"coordinates":[5,5],"type":"Point"}`)
	assertJSON(t, "geoCentroid(multiPoint)", `{"coordinates":[7.666666666666666,7.666666666666666],"type":"Point"}`)
	assertJSON(t, "geoCentroid(line)", `{"coordinates":[5,5],"type":"Point"}`)
}

func TestGeoFromWkt(t *testing.T) {
	assertJSON(t, `geoFromWkt("POINT (13.4 52.5)")`, `{"coordinates":[13.4,52.5],"type":"Point"}`)
	assertJSON(t, `geoFromWkt("SRID=4326;point z(1 2 3)")`, `{"coordinates":[1,2,3],"type":"Point"}`)
	assertJSON(t, `geoFromWkt("MULTIPOINT (1 2, 3 4)")`, `{"coordinates":[[1,2],[3,4]],"type":"MultiPoint"}`)
	assertJSON(t, `geoToWkt(geoFromWkt("POINT (0.00001 1e-5)"))`, `"POINT (1.0E-5 1.0E-5)"`)
	for _, wkt := range []string{"POINT (200 0)", "SRID=3857;POINT (1 2)", "GEOMETRYCOLLECTION (POINT (1 2))", "POINT EMPTY", "POINT M (1 2 3)", "POLYGON ((0 0, 1 0, 1 1, 0 1))", "nonsense"} {
		if _, err := runGeo(t, `geoFromWkt("`+wkt+`")`, map[string]any{}, DefaultSettings()); err == nil {
			t.Errorf("geoFromWkt(%q) did not fail", wkt)
		}
	}
}

func TestGeoMeasurements(t *testing.T) {
	assertNear(t, "geoDistance(geoPoint(0, 0), geoPoint(1, 0))", metersPerDegree, 1e-12)
	assertNear(t, "geoDistance(geoPoint(0, 0), geoPoint(0, 0))", 0, 0)
	// altitudes are ignored
	assertNear(t, "geoDistance(geoPoint(0, 0, 1000), geoPoint(1, 0, 0))", metersPerDegree, 1e-12)
	// Berlin - Paris, haversine with the mean radius
	assertNear(t, "geoDistance(geoPoint(13.4050, 52.5200), geoPoint(2.3522, 48.8566))", 877464, 1e-3)
	// point to segment (the equator is a great circle), point to polygon (the edge on the meridian 10)
	assertNear(t, "geoDistance(geoPoint(0, 1), geoFromWkt('LINESTRING (-1 0, 1 0)'))", metersPerDegree, 1e-9)
	assertNear(t, "geoDistance(outside, square)", math.Asin(math.Sin(5*math.Pi/180)*math.Cos(5*math.Pi/180))*EarthRadius, 1e-9)
	// the closest points are the upper corners: meridians converge towards the pole
	assertNear(t, "geoDistance(square, far)", degreesBetween(10, 10, 20, 10)*metersPerDegree, 1e-9)
	assertNear(t, "geoDistance(square, outside)", math.Asin(math.Sin(5*math.Pi/180)*math.Cos(5*math.Pi/180))*EarthRadius, 1e-9)
	// intersecting and contained geometries have no distance, also points in holes are away from the polygon
	assertNear(t, "geoDistance(square, overlapping)", 0, 0)
	assertNear(t, "geoDistance(square, inside)", 0, 0)
	assertNear(t, "geoDistance(square, innerLine)", 0, 0)
	assertNear(t, "geoDistance(innerLine, square)", 0, 0)
	assertNear(t, "geoDistance(square, small)", 0, 0)
	assertNear(t, "geoDistance(small, square)", 0, 0)
	assertNear(t, "geoDistance(withHole, point)", math.Asin(math.Sin(math.Pi/180)*math.Cos(5*math.Pi/180))*EarthRadius, 1e-2)
	assertJSON(t, "geoWithinDistance(geoPoint(0, 0), geoPoint(1, 0), 111200)", "true")
	assertJSON(t, "geoWithinDistance(geoPoint(0, 0), geoPoint(1, 0), 111190)", "false")
	assertJSON(t, "geoWithinDistance(square, far, 1)", "false")
	assertJSON(t, "geoWithinDistance(square, inside, 0)", "true")
	assertJSON(t, "geoWithinDistance(square, inside, -1)", "false")

	// a great circle arc, shorter than the parallel at 5 degrees
	assertNear(t, "geoLength(line)", degreesBetween(-5, 5, 15, 5)*metersPerDegree, 1e-12)
	assertNear(t, "geoLength(geoFromWkt('LINESTRING (0 0, 1 0)'))", metersPerDegree, 1e-12)
	assertNear(t, "geoLength(line3d)", metersPerDegree, 1e-12)
	assertNear(t, "geoLength(multiLine)", 2*metersPerDegree, 1e-4)
	// perimeter of polygons
	assertNear(t, "geoLength(degree)", 4*metersPerDegree, 1e-4)

	// a 1x1 degree square at the equator, R^2 * dLon * (sin(lat2) - sin(lat1)) for the area between two parallels
	assertNear(t, "geoArea(degree)", EarthRadius*EarthRadius*(math.Pi/180)*math.Sin(math.Pi/180), 1e-4)
	// an eighth of the sphere, orientation does not matter
	assertNear(t, "geoArea(octant)", math.Pi/2*EarthRadius*EarthRadius, 1e-12)
	assertNear(t, "geoArea(geoFromWkt('POLYGON ((0 0, 0 90, 90 0, 0 0))'))", math.Pi/2*EarthRadius*EarthRadius, 1e-12)
	// holes are excluded, multi polygons sum up
	assertNear(t, "geoArea(withHole) / geoArea(square)", 0.96, 1e-2)
	assertNear(t, "geoArea(multiPolygon) / geoArea(degree)", 2, 1e-3)
	assertNear(t, "geoArea(square3d) - geoArea(square)", 0, 0)
}

func TestGeoAntimeridianAndPoles(t *testing.T) {
	// measurements take the short way across the antimeridian
	assertNear(t, "geoDistance(east, west)", metersPerDegree, 1e-9)
	assertNear(t, "geoLength(antimeridianLine)", 2*metersPerDegree, 1e-9)
	// lines are segments on great circles in every measurement, so the line from 179 to -179 touches (180, 0) and
	// passes (0, 0) at half of the circumference
	assertNear(t, "geoDistance(geoPoint(180, 0), antimeridianLine)", 0, 0)
	assertNear(t, "geoDistance(geoPoint(-180, 0.5), antimeridianLine)", metersPerDegree/2, 1e-9)
	assertNear(t, "geoDistance(geoPoint(0, 0), antimeridianLine)", 179*metersPerDegree, 1e-9)
	assertJSON(t, "geoWithinDistance(geoPoint(180, 0), antimeridianLine, 1)", "true")
	assertJSON(t, "geoWithinDistance(geoPoint(0, 0), antimeridianLine, 1)", "false")
	assertNear(t, "geoDistance(geoFromWkt('LINESTRING (180 -1, 180 1)'), antimeridianLine)", 0, 0)
	assertJSON(t, "geoContains(geoFromWkt('POLYGON ((-170 -10, 170 -10, 170 10, -170 10, -170 -10))'), geoPoint(0, 0))", "true")
	// a polygon edge of 180 degrees or more is the long way round for the predicates but the short arc on the sphere:
	// the measurements reject it, a polygon across the antimeridian is split into a MultiPolygon instead
	for _, wkt := range []string{
		"POLYGON ((179 0, -179 0, -179 1, 179 1, 179 0))",
		"POLYGON ((-170 -10, 170 -10, 170 10, -170 10, -170 -10))",
		"POLYGON ((-180 80, 180 80, 180 90, -180 90, -180 80))",
	} {
		p := "geoFromWkt('" + wkt + "')"
		for _, expression := range []string{
			"geoArea(" + p + ")", "geoLength(" + p + ")", "geoDistance(" + p + ", geoPoint(0, 0))",
			"geoDistance(geoPoint(0, 0), " + p + ")", "geoWithinDistance(" + p + ", geoPoint(0, 0), 1)",
		} {
			_, err := runGeo(t, expression, map[string]any{}, DefaultSettings())
			if err == nil || !strings.Contains(err.Error(), "spans 180 degrees or more") {
				t.Errorf("%s with %s: got %v, want the edge error", expression, wkt, err)
			}
		}
	}
	assertNear(t, "geoArea(geoFromWkt('MULTIPOLYGON (((179 0, 180 0, 180 1, 179 1, 179 0)), ((-180 0, -179 0, -179 1, -180 1, -180 0)))')) / geoArea(degree)", 2, 1e-3)
	// over the pole
	assertNear(t, "geoDistance(nearPoleA, nearPoleB)", metersPerDegree, 1e-9)
	assertNear(t, "geoDistance(poleA, poleB)", 0, 0)
	assertNear(t, "geoLength(geoFromWkt('LINESTRING (0 89, 180 89)'))", 2*metersPerDegree, 1e-9)
	// the borders of the ranges are valid
	assertJSON(t, "geoIsValid(bounds)", "true")
	assertJSON(t, "geoContains(bounds, geoPoint(179.9, 89.9))", "true")
	assertJSON(t, "[geoIsValid(lonTooBig), geoIsValid(latTooSmall)]", "[false,false]")
	// predicates are planar: the line from 179 to -179 runs through the whole map in longitude and latitude
	assertJSON(t, "geoIntersects(antimeridianLine, geoPoint(0, 0))", "true")
	assertJSON(t, "geoIntersects(antimeridianLine, geoPoint(180, 0))", "false")
}

func TestGeoPredicates(t *testing.T) {
	// a, b: intersects, disjoint, contains (a contains b), within (a within b)
	cases := []struct {
		a, b string
		want string
	}{
		{"square", "inside", "[true,false,true,false]"},
		{"inside", "square", "[true,false,false,true]"},
		{"square", "onEdge", "[true,false,false,false]"}, // the boundary is not the interior
		{"square", "outside", "[false,true,false,false]"},
		{"withHole", "point", "[false,true,false,false]"}, // in the hole
		{"withHole", "inside", "[true,false,true,false]"},
		{"square", "small", "[true,false,true,false]"},
		{"small", "square", "[true,false,false,true]"},
		{"square", "overlapping", "[true,false,false,false]"},
		{"square", "far", "[false,true,false,false]"},
		{"square", "line", "[true,false,false,false]"},
		{"square", "innerLine", "[true,false,true,false]"},
		{"square", "multiPoint", "[true,false,false,false]"},
		{"multiPolygon", "geoPoint(2.5, 2.5)", "[true,false,true,false]"},
		{"multiPolygon", "geoPoint(1.5, 1.5)", "[false,true,false,false]"},
		{"line", "geoPoint(0, 5)", "[true,false,true,false]"},
		{"multiLine", "geoPoint(0.5, 1)", "[true,false,true,false]"},
		{"point", "point", "[true,false,true,true]"},
		{"point3d", "geoPoint(13.4, 52.5, 0)", "[true,false,true,true]"}, // altitudes are ignored
		{"square3d", "inside", "[true,false,true,false]"},
	}
	for _, c := range cases {
		expression := "[geoIntersects(A, B), geoDisjoint(A, B), geoContains(A, B), geoWithin(A, B)]"
		expression = strings.NewReplacer("A", c.a, "B", c.b).Replace(expression)
		assertJSON(t, expression, c.want)
	}
}

func TestGeoInvalidInput(t *testing.T) {
	invalid := map[string]string{
		"lonTooBig":         "longitude 180.0001 is outside",
		"latTooSmall":       "latitude -90.5 is outside",
		"unclosed":          "not closed",
		"shortRing":         "at least 4 are required",
		"bowtie":            "invalid GeoJSON Polygon",
		"shortLine":         "at least 2 are required",
		"repeatedLine":      "invalid GeoJSON LineString",
		"mixedDims":         "mixed",
		"fourNumbers":       "has 4 numbers",
		"collection":        "unsupported type",
		"noCoordinates":     "coordinates is missing",
		"stringCoordinates": "not a finite number",
		"emptyMulti":        "at least 1 are required",
		"overlappingMulti":  "invalid GeoJSON MultiPolygon",
	}
	env := geoEnv(t)
	// values whose type is only known at runtime, e.g. members of JSON objects
	env["wrap"] = map[string]any{"nothing": nil, "text": "POINT (1 2)", "number": 4}
	invalid["wrap.nothing"] = "got nil"
	invalid["wrap.text"] = "got string"
	invalid["wrap.number"] = "got int"
	for name, message := range invalid {
		result, err := runGeo(t, "geoIsValid("+name+")", env, DefaultSettings())
		if err != nil || result != false {
			t.Errorf("geoIsValid(%s) = %v, %v; want false", name, result, err)
		}
		_, err = runGeo(t, "geoArea("+name+")", env, DefaultSettings())
		if err == nil || !strings.Contains(err.Error(), message) || !strings.Contains(err.Error(), "geoArea") {
			t.Errorf("geoArea(%s): error %v, want it to contain %q", name, err, message)
		}
	}
	for _, expression := range []string{"geoAlt(point)", "geoLon(square)", "geoPoint(181, 0)", "geoPoint(0, 0, 0) and geoPoint(0, 1/0)", "geoWithinDistance(point, point, 0/0)"} {
		if _, err := runGeo(t, expression, env, DefaultSettings()); err == nil {
			t.Errorf("%s did not fail", expression)
		}
	}
}

func TestGeoTypesAreCheckedAtCompileTime(t *testing.T) {
	env := geoEnv(t)
	for _, expression := range []string{`geoPoint("13", 52)`, `geoPoint(1)`, `geoPoint(1, 2, 3, 4)`, `geoArea(1)`, `geoArea("POINT (1 2)")`, `geoDistance(point)`, `geoType(point) + 1`, `geoWithinDistance(point, point, "1")`, `geoFromWkt(1)`} {
		if _, err := Compile(expression, env, Options(DefaultSettings())...); err == nil {
			t.Errorf("%s compiled", expression)
		}
	}
	// untyped values (members of JSON objects) and map literals are accepted
	assertJSON(t, `geoType({type: "Point", coordinates: [1, 2]})`, `"Point"`)
	assertJSON(t, `geoArea(geoFromWkt("POINT (1 2)")) == 0`, "true")
}

func TestGeoPositionLimit(t *testing.T) {
	env := geoEnv(t)
	settings := Settings{MaxGeoPositions: 5}
	for expression, want := range map[string]any{
		"geoArea(square) > 0":            true, // 5 positions
		"geoIsValid(withHole)":           false,
		"geoIsValid(square)":             true,
		"geoIntersects(square, point)":   nil, // 6 positions in one call
		"geoArea(withHole)":              nil,
		"geoFromWkt(geoToWkt(withHole))": nil,
		// the limit applies per call
		"geoArea(square) + geoArea(square) > 0": true,
	} {
		result, err := runGeo(t, expression, env, settings)
		if want == nil {
			if err == nil || !strings.Contains(err.Error(), "more than 5 positions") {
				t.Errorf("%s: %v, %v; want the limit error", expression, result, err)
			}
			continue
		}
		if err != nil || !reflect.DeepEqual(result, want) {
			t.Errorf("%s = %v, %v; want %v", expression, result, err, want)
		}
	}
	// 0 means the default
	if _, err := runGeo(t, "geoArea(withHole)", env, Settings{}); err != nil {
		t.Error(err)
	}
}

func TestGeoEngineSettings(t *testing.T) {
	e := NewEngine(10)
	request := `{"expressions":["geoArea(document.location) > 0"],"parameters":{"document":{"location":{"type":"Polygon","coordinates":[[[0,0],[1,0],[1,1],[0,1],[0,0]]]}}},"maxGeoPositions":%d}`
	if resp := eval(t, e, strings.Replace(request, "%d", "0", 1)); string(resp.Results[0].Value) != "true" {
		t.Fatalf("%+v", resp)
	}
	// the compiled program of the default settings is not reused with other settings
	resp := eval(t, e, strings.Replace(request, "%d", "4", 1))
	if resp.Results[0].Kind != KindRuntime || !strings.Contains(resp.Results[0].Error, "more than 4 positions") {
		t.Fatalf("%+v", resp)
	}
}

func TestGeoLargeInput(t *testing.T) {
	// a circle with many positions stays fast enough for rules, when the limit is raised above the default
	const n = 50000
	ring := make([]any, 0, n+1)
	for i := 0; i < n; i++ {
		a := 2 * math.Pi * float64(i) / n
		ring = append(ring, []any{10 + 5*math.Cos(a), 50 + 5*math.Sin(a)})
	}
	ring = append(ring, ring[0])
	env := map[string]any{"circle": map[string]any{"type": "Polygon", "coordinates": []any{ring}}}
	result, err := runGeo(t, "geoContains(circle, geoPoint(10, 50)) && geoArea(circle) > 0 && geoWithinDistance(circle, geoPoint(10, 56), 120000)", env, Settings{MaxGeoPositions: 2 * n})
	if err != nil || result != true {
		t.Fatalf("%v, %v", result, err)
	}
}
