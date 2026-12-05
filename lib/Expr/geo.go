package emberexpr

import (
	"encoding/json"
	"errors"
	"fmt"
	"math"
	"reflect"
	"regexp"
	"slices"
	"strings"

	"github.com/expr-lang/expr"
	"github.com/peterstace/simplefeatures/geom"
)

// Geo functions. Geometries are GeoJSON objects (map[string]any) of one of the six geometry types which Ember Nexus
// stores: Point, LineString, Polygon, MultiPoint, MultiLineString and MultiPolygon. Coordinates are WGS 84 longitude
// and latitude, optionally followed by an altitude.
//
// Predicates (geoIntersects, geoDisjoint, geoContains, geoWithin) and geoCentroid/geoBbox are planar in longitude and
// latitude, like the geo_shape queries of Elasticsearch. Measurements (geoDistance, geoLength, geoArea,
// geoWithinDistance) are geodesic on a sphere with the mean radius of the Earth, in meters. Altitudes are ignored by
// both. Invalid geometries are errors, which fail the expression; geoIsValid is the only function which accepts
// anything.

// GeometryTypes are the GeoJSON geometry types which the geo functions accept.
var GeometryTypes = []string{"Point", "LineString", "Polygon", "MultiPoint", "MultiLineString", "MultiPolygon"}

type geoMap = map[string]any

type geoPosition []float64

// geoValue is a validated geometry.
type geoValue struct {
	typ  string
	dims int
	// exactly one of these is set, depending on the type; single geometries have one entry
	points []geoPosition
	lines  [][]geoPosition
	polys  [][][]geoPosition
	// planar geometry without altitudes, for predicates
	planar geom.Geometry
}

// geoBudget counts the positions which one call of a function reads.
type geoBudget struct {
	max  int
	used int
}

func (b *geoBudget) take(n int) error {
	b.used += n
	if b.used > b.max {
		return fmt.Errorf("the geometries have more than %d positions", b.max)
	}
	return nil
}

func geoOptions(settings Settings) []expr.Option {
	maxPositions := settings.MaxGeoPositions
	newBudget := func() *geoBudget { return &geoBudget{max: maxPositions} }

	// geometry functions which take one geometry
	unary := func(name string, fn func(g *geoValue) (any, error), types ...any) expr.Option {
		return expr.Function(name, func(params ...any) (any, error) {
			g, err := parseGeo(params[0], newBudget())
			if err != nil {
				return nil, fmt.Errorf("%s: %w", name, err)
			}
			result, err := fn(g)
			if err != nil {
				return nil, fmt.Errorf("%s: %w", name, err)
			}
			return result, nil
		}, types...)
	}
	// geometry functions which take two geometries
	binary := func(name string, fn func(a, b *geoValue, params []any) (any, error), types ...any) expr.Option {
		return expr.Function(name, func(params ...any) (any, error) {
			budget := newBudget()
			a, err := parseGeo(params[0], budget)
			if err != nil {
				return nil, fmt.Errorf("%s: first geometry: %w", name, err)
			}
			b, err := parseGeo(params[1], budget)
			if err != nil {
				return nil, fmt.Errorf("%s: second geometry: %w", name, err)
			}
			result, err := fn(a, b, params[2:])
			if err != nil {
				return nil, fmt.Errorf("%s: %w", name, err)
			}
			return result, nil
		}, types...)
	}
	relation := func(name string, fn func(a, b geom.Geometry) (bool, error)) expr.Option {
		return binary(name, func(a, b *geoValue, _ []any) (any, error) {
			return fn(a.planar, b.planar)
		}, new(func(geoMap, geoMap) bool))
	}

	return []expr.Option{
		expr.Function("geoPoint", func(params ...any) (any, error) {
			position := make([]any, len(params))
			for i, p := range params {
				f, ok := toFloat(p)
				if !ok {
					return nil, fmt.Errorf("geoPoint: argument %d is not a number", i+1)
				}
				position[i] = f
			}
			point := geoMap{"type": "Point", "coordinates": position}
			if _, err := parseGeo(point, newBudget()); err != nil {
				return nil, fmt.Errorf("geoPoint: %w", err)
			}
			return point, nil
		}, new(func(float64, float64) geoMap), new(func(float64, float64, float64) geoMap)),

		expr.Function("geoFromWkt", func(params ...any) (any, error) {
			text, ok := params[0].(string)
			if !ok {
				return nil, errors.New("geoFromWkt: expected a string")
			}
			g, err := geoFromWkt(text, newBudget())
			if err != nil {
				return nil, fmt.Errorf("geoFromWkt: %w", err)
			}
			return g, nil
		}, new(func(string) geoMap)),

		unary("geoToWkt", func(g *geoValue) (any, error) { return g.wkt(), nil }, new(func(geoMap) string)),

		unary("geoType", func(g *geoValue) (any, error) { return g.typ, nil }, new(func(geoMap) string)),

		unary("geoLon", func(g *geoValue) (any, error) {
			p, err := g.point()
			if err != nil {
				return nil, err
			}
			return p[0], nil
		}, new(func(geoMap) float64)),

		unary("geoLat", func(g *geoValue) (any, error) {
			p, err := g.point()
			if err != nil {
				return nil, err
			}
			return p[1], nil
		}, new(func(geoMap) float64)),

		unary("geoAlt", func(g *geoValue) (any, error) {
			p, err := g.point()
			if err != nil {
				return nil, err
			}
			if len(p) < 3 {
				return nil, errors.New("the point has no altitude")
			}
			return p[2], nil
		}, new(func(geoMap) float64)),

		unary("geoBbox", func(g *geoValue) (any, error) {
			minXY, maxXY, _ := g.planar.Envelope().MinMaxXYs()
			return []float64{minXY.X, minXY.Y, maxXY.X, maxXY.Y}, nil
		}, new(func(geoMap) []float64)),

		unary("geoCentroid", func(g *geoValue) (any, error) {
			xy, ok := g.planar.Centroid().XY()
			if !ok {
				return nil, errors.New("the geometry has no centroid")
			}
			return geoMap{"type": "Point", "coordinates": []any{xy.X, xy.Y}}, nil
		}, new(func(geoMap) geoMap)),

		expr.Function("geoIsValid", func(params ...any) (any, error) {
			_, err := parseGeo(params[0], newBudget())
			return err == nil, nil
		}, new(func(any) bool)),

		binary("geoDistance", func(a, b *geoValue, _ []any) (any, error) {
			if err := checkPolygonEdges(a, b); err != nil {
				return nil, err
			}
			return geoDistance(a, b, 0), nil
		}, new(func(geoMap, geoMap) float64)),

		binary("geoWithinDistance", func(a, b *geoValue, params []any) (any, error) {
			meters, ok := toFloat(params[0])
			if !ok || math.IsNaN(meters) {
				return nil, errors.New("the distance is not a number")
			}
			if err := checkPolygonEdges(a, b); err != nil {
				return nil, err
			}
			if meters < 0 {
				return false, nil
			}
			return geoDistance(a, b, meters) <= meters, nil
		}, new(func(geoMap, geoMap, float64) bool)),

		unary("geoLength", func(g *geoValue) (any, error) {
			if err := checkPolygonEdges(g); err != nil {
				return nil, err
			}
			return geoLength(g), nil
		}, new(func(geoMap) float64)),

		unary("geoArea", func(g *geoValue) (any, error) {
			if err := checkPolygonEdges(g); err != nil {
				return nil, err
			}
			return geoArea(g), nil
		}, new(func(geoMap) float64)),

		relation("geoIntersects", func(a, b geom.Geometry) (bool, error) { return geom.Intersects(a, b), nil }),
		relation("geoDisjoint", geom.Disjoint),
		relation("geoContains", geom.Contains),
		relation("geoWithin", geom.Within),
	}
}

func (g *geoValue) point() (geoPosition, error) {
	if g.typ != "Point" {
		return nil, fmt.Errorf("expected a Point, got a %s", g.typ)
	}
	return g.points[0], nil
}

// parseGeo validates a GeoJSON geometry: one of the six types, positions of 2 or 3 finite numbers (the same number in
// the whole geometry), longitudes in [-180, 180] and latitudes in [-90, 90], at least 2 distinct positions per line
// string, closed rings of at least 4 positions which do not intersect themselves, and the other rules of valid
// polygons of the OGC Simple Features standard.
func parseGeo(value any, budget *geoBudget) (*geoValue, error) {
	m, ok := value.(map[string]any)
	if !ok {
		if value == nil {
			return nil, errors.New("expected a GeoJSON geometry, got nil")
		}
		return nil, fmt.Errorf("expected a GeoJSON geometry, got %T", value)
	}
	typ, ok := m["type"].(string)
	if !ok {
		return nil, errors.New("invalid GeoJSON: the member type is missing or not a string")
	}
	if !slices.Contains(GeometryTypes, typ) {
		return nil, fmt.Errorf("invalid GeoJSON: unsupported type %q, expected one of %s", typ, strings.Join(GeometryTypes, ", "))
	}
	coordinates, ok := m["coordinates"]
	if !ok {
		return nil, errors.New("invalid GeoJSON: the member coordinates is missing")
	}
	p := &geoParser{budget: budget}
	g := &geoValue{typ: typ}
	var err error
	switch typ {
	case "Point":
		var position geoPosition
		position, err = p.position(coordinates)
		g.points = []geoPosition{position}
	case "MultiPoint":
		g.points, err = p.positions(coordinates, 1, "a MultiPoint")
	case "LineString":
		var line []geoPosition
		line, err = p.positions(coordinates, 2, "a LineString")
		g.lines = [][]geoPosition{line}
	case "MultiLineString":
		g.lines, err = p.lines(coordinates)
	case "Polygon":
		var poly [][]geoPosition
		poly, err = p.polygon(coordinates)
		g.polys = [][][]geoPosition{poly}
	default:
		g.polys, err = p.polygons(coordinates)
	}
	if err != nil {
		var limit *geoLimitError
		if errors.As(err, &limit) {
			return nil, limit.err
		}
		return nil, fmt.Errorf("invalid GeoJSON %s: %w", typ, err)
	}
	g.dims = p.dims
	g.planar = g.toPlanar()
	if err := g.planar.Validate(); err != nil {
		return nil, fmt.Errorf("invalid GeoJSON %s: %w", typ, err)
	}
	return g, nil
}

type geoLimitError struct{ err error }

func (e *geoLimitError) Error() string { return e.err.Error() }

type geoParser struct {
	budget *geoBudget
	dims   int
}

func (p *geoParser) position(value any) (geoPosition, error) {
	if err := p.budget.take(1); err != nil {
		return nil, &geoLimitError{err}
	}
	items, ok := toSlice(value)
	if !ok {
		return nil, errors.New("a position is not a list of numbers")
	}
	if len(items) != 2 && len(items) != 3 {
		return nil, fmt.Errorf("a position has %d numbers, expected 2 (longitude, latitude) or 3 (with altitude)", len(items))
	}
	if p.dims == 0 {
		p.dims = len(items)
	} else if p.dims != len(items) {
		return nil, errors.New("positions with and without altitude are mixed")
	}
	position := make(geoPosition, len(items))
	for i, item := range items {
		f, ok := toFloat(item)
		if !ok || math.IsNaN(f) || math.IsInf(f, 0) {
			return nil, errors.New("a position contains a value which is not a finite number")
		}
		position[i] = f
	}
	if position[0] < -180 || position[0] > 180 {
		return nil, fmt.Errorf("the longitude %v is outside of [-180, 180]", position[0])
	}
	if position[1] < -90 || position[1] > 90 {
		return nil, fmt.Errorf("the latitude %v is outside of [-90, 90]", position[1])
	}
	return position, nil
}

func (p *geoParser) positions(value any, minimum int, of string) ([]geoPosition, error) {
	items, ok := toSlice(value)
	if !ok {
		return nil, fmt.Errorf("the coordinates of %s are not a list of positions", of)
	}
	if len(items) < minimum {
		return nil, fmt.Errorf("%s has %d positions, at least %d are required", of, len(items), minimum)
	}
	positions := make([]geoPosition, len(items))
	for i, item := range items {
		position, err := p.position(item)
		if err != nil {
			return nil, err
		}
		positions[i] = position
	}
	return positions, nil
}

func (p *geoParser) lines(value any) ([][]geoPosition, error) {
	items, ok := toSlice(value)
	if !ok || len(items) == 0 {
		return nil, errors.New("the coordinates are not a non-empty list of line strings")
	}
	lines := make([][]geoPosition, len(items))
	for i, item := range items {
		line, err := p.positions(item, 2, fmt.Sprintf("the line string at index %d", i))
		if err != nil {
			return nil, err
		}
		lines[i] = line
	}
	return lines, nil
}

func (p *geoParser) polygon(value any) ([][]geoPosition, error) {
	items, ok := toSlice(value)
	if !ok || len(items) == 0 {
		return nil, errors.New("the coordinates of a polygon are not a non-empty list of rings")
	}
	rings := make([][]geoPosition, len(items))
	for i, item := range items {
		ring, err := p.positions(item, 4, fmt.Sprintf("the ring at index %d", i))
		if err != nil {
			return nil, err
		}
		first, last := ring[0], ring[len(ring)-1]
		for d := range first {
			if first[d] != last[d] {
				return nil, fmt.Errorf("the ring at index %d is not closed, its first and last position differ", i)
			}
		}
		rings[i] = ring
	}
	return rings, nil
}

func (p *geoParser) polygons(value any) ([][][]geoPosition, error) {
	items, ok := toSlice(value)
	if !ok || len(items) == 0 {
		return nil, errors.New("the coordinates are not a non-empty list of polygons")
	}
	polys := make([][][]geoPosition, len(items))
	for i, item := range items {
		poly, err := p.polygon(item)
		if err != nil {
			return nil, fmt.Errorf("polygon at index %d: %w", i, err)
		}
		polys[i] = poly
	}
	return polys, nil
}

func sequenceOf(positions []geoPosition) geom.Sequence {
	xy := make([]float64, 0, 2*len(positions))
	for _, p := range positions {
		xy = append(xy, p[0], p[1])
	}
	return geom.NewSequence(xy, geom.DimXY)
}

func polygonOf(rings [][]geoPosition) geom.Polygon {
	lines := make([]geom.LineString, len(rings))
	for i, ring := range rings {
		lines[i] = geom.NewLineString(sequenceOf(ring))
	}
	return geom.NewPolygon(lines)
}

func (g *geoValue) toPlanar() geom.Geometry {
	switch g.typ {
	case "Point":
		return geom.XY{X: g.points[0][0], Y: g.points[0][1]}.AsPoint().AsGeometry()
	case "MultiPoint":
		points := make([]geom.Point, len(g.points))
		for i, p := range g.points {
			points[i] = geom.XY{X: p[0], Y: p[1]}.AsPoint()
		}
		return geom.NewMultiPoint(points).AsGeometry()
	case "LineString":
		return geom.NewLineString(sequenceOf(g.lines[0])).AsGeometry()
	case "MultiLineString":
		lines := make([]geom.LineString, len(g.lines))
		for i, line := range g.lines {
			lines[i] = geom.NewLineString(sequenceOf(line))
		}
		return geom.NewMultiLineString(lines).AsGeometry()
	case "Polygon":
		return polygonOf(g.polys[0]).AsGeometry()
	default:
		polys := make([]geom.Polygon, len(g.polys))
		for i, poly := range g.polys {
			polys[i] = polygonOf(poly)
		}
		return geom.NewMultiPolygon(polys).AsGeometry()
	}
}

// wkt writes the geometry like the API does for `Prefer: geometry=wkt`, e.g. `POINT (13.4 52.5)`, `POINT Z (1 2 3)`
// and `MULTIPOINT ((1 2), (3 4))`.
func (g *geoValue) wkt() string {
	var b strings.Builder
	b.WriteString(strings.ToUpper(g.typ))
	if g.dims == 3 {
		b.WriteString(" Z")
	}
	b.WriteByte(' ')
	writePositions := func(positions []geoPosition) {
		b.WriteByte('(')
		for i, p := range positions {
			if i > 0 {
				b.WriteString(", ")
			}
			for j, f := range p {
				if j > 0 {
					b.WriteByte(' ')
				}
				b.WriteString(formatWktNumber(f))
			}
		}
		b.WriteByte(')')
	}
	writeRings := func(rings [][]geoPosition) {
		b.WriteByte('(')
		for i, ring := range rings {
			if i > 0 {
				b.WriteString(", ")
			}
			writePositions(ring)
		}
		b.WriteByte(')')
	}
	switch g.typ {
	case "Point":
		writePositions(g.points)
	case "MultiPoint":
		b.WriteByte('(')
		for i, p := range g.points {
			if i > 0 {
				b.WriteString(", ")
			}
			writePositions([]geoPosition{p})
		}
		b.WriteByte(')')
	case "LineString":
		writePositions(g.lines[0])
	case "MultiLineString":
		writeRings(g.lines)
	case "Polygon":
		writeRings(g.polys[0])
	default:
		b.WriteByte('(')
		for i, poly := range g.polys {
			if i > 0 {
				b.WriteString(", ")
			}
			writeRings(poly)
		}
		b.WriteByte(')')
	}
	return b.String()
}

var sridPrefix = regexp.MustCompile(`(?i)^\s*SRID=(\d+);`)

// geoFromWkt parses WKT (optionally with the prefix `SRID=4326;`) into a GeoJSON geometry.
func geoFromWkt(text string, budget *geoBudget) (geoMap, error) {
	if m := sridPrefix.FindStringSubmatch(text); m != nil {
		if m[1] != "4326" {
			return nil, fmt.Errorf("unsupported SRID %s, only 4326 (WGS 84) is supported", m[1])
		}
		text = text[len(m[0]):]
	}
	// keywords are case insensitive, the parser only knows upper case ones
	parsed, err := geom.UnmarshalWKT(strings.ToUpper(text), geom.NoValidate{})
	if err != nil {
		return nil, fmt.Errorf("invalid WKT: %w", err)
	}
	if parsed.IsGeometryCollection() {
		return nil, errors.New("GEOMETRYCOLLECTION is not supported")
	}
	if parsed.IsEmpty() {
		return nil, errors.New("empty geometries are not supported")
	}
	ctype := parsed.CoordinatesType()
	if ctype == geom.DimXYM || ctype == geom.DimXYZM {
		return nil, errors.New("M coordinates are not supported")
	}
	encoded, err := parsed.MarshalJSON()
	if err != nil {
		return nil, fmt.Errorf("invalid WKT: %w", err)
	}
	var g geoMap
	if err := json.Unmarshal(encoded, &g); err != nil {
		return nil, fmt.Errorf("invalid WKT: %w", err)
	}
	if _, err := parseGeo(g, budget); err != nil {
		return nil, err
	}
	return g, nil
}

// formatWktNumber writes numbers the way PHP casts floats to strings: the shortest representation, whole numbers
// without fraction and very small or big numbers with exponent (`1.0E-5`).
func formatWktNumber(f float64) string {
	abs := math.Abs(f)
	if f == 0 {
		return "0"
	}
	if abs >= 1e-4 && abs < 1e15 {
		return fmtFloat(f, 'f')
	}
	s := fmtFloat(f, 'e') // e.g. 1e-05
	mantissa, exponent, _ := strings.Cut(s, "e")
	if !strings.Contains(mantissa, ".") {
		mantissa += ".0"
	}
	sign := ""
	if strings.HasPrefix(exponent, "-") {
		sign = "-"
	}
	exponent = strings.TrimLeft(exponent, "+-0")
	return mantissa + "E" + sign + exponent
}

func toSlice(value any) ([]any, bool) {
	if items, ok := value.([]any); ok {
		return items, true
	}
	v := reflect.ValueOf(value)
	if !v.IsValid() || (v.Kind() != reflect.Slice && v.Kind() != reflect.Array) {
		return nil, false
	}
	items := make([]any, v.Len())
	for i := range items {
		items[i] = v.Index(i).Interface()
	}
	return items, true
}

func toFloat(value any) (float64, bool) {
	switch v := value.(type) {
	case float64:
		return v, true
	case int:
		return float64(v), true
	case float32:
		return float64(v), true
	case int8:
		return float64(v), true
	case int16:
		return float64(v), true
	case int32:
		return float64(v), true
	case int64:
		return float64(v), true
	case uint:
		return float64(v), true
	case uint8:
		return float64(v), true
	case uint16:
		return float64(v), true
	case uint32:
		return float64(v), true
	case uint64:
		return float64(v), true
	default:
		return 0, false
	}
}
