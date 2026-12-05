package emberexpr

import (
	"fmt"
	"math"
	"strconv"

	"github.com/peterstace/simplefeatures/geom"
)

// Geodesic measurements on a sphere with the mean radius of the Earth (IUGG), the model which Elasticsearch (`arc`
// distances) and MongoDB (2dsphere) use as well. Segments are the shortest great circle arcs between their positions,
// so a segment from longitude 179 to -179 crosses the antimeridian and is 2 degrees long. Altitudes are ignored.

// EarthRadius is the mean radius of the Earth in meters.
const EarthRadius = 6371008.8

type vec3 [3]float64

func toVec(p geoPosition) vec3 {
	lon, lat := p[0]*math.Pi/180, p[1]*math.Pi/180
	return vec3{math.Cos(lat) * math.Cos(lon), math.Cos(lat) * math.Sin(lon), math.Sin(lat)}
}

func (a vec3) dot(b vec3) float64 { return a[0]*b[0] + a[1]*b[1] + a[2]*b[2] }

func (a vec3) cross(b vec3) vec3 {
	return vec3{a[1]*b[2] - a[2]*b[1], a[2]*b[0] - a[0]*b[2], a[0]*b[1] - a[1]*b[0]}
}

func (a vec3) norm() float64 { return math.Sqrt(a.dot(a)) }

func (a vec3) scale(f float64) vec3 { return vec3{a[0] * f, a[1] * f, a[2] * f} }

func (a vec3) sub(b vec3) vec3 { return vec3{a[0] - b[0], a[1] - b[1], a[2] - b[2]} }

// angle returns the central angle between two unit vectors, numerically stable for small and large angles.
func angle(a, b vec3) float64 { return math.Atan2(a.cross(b).norm(), a.dot(b)) }

const geoEpsilon = 1e-15

// pointSegmentAngle returns the central angle between p and the closest point of the arc from a to b.
func pointSegmentAngle(p, a, b vec3) float64 {
	endpoints := math.Min(angle(p, a), angle(p, b))
	n := a.cross(b)
	nn := n.norm()
	if nn < geoEpsilon { // a and b are the same (or antipodal) points
		return endpoints
	}
	n = n.scale(1 / nn)
	d := p.dot(n)
	projected := p.sub(n.scale(d))
	pn := projected.norm()
	if pn < geoEpsilon { // p is a pole of the great circle, all of its points are 90 degrees away
		return endpoints
	}
	projected = projected.scale(1 / pn)
	if a.cross(projected).dot(n) >= 0 && projected.cross(b).dot(n) >= 0 {
		return math.Atan2(math.Abs(d), pn)
	}
	return endpoints
}

// arcsIntersect returns whether the arcs a-b and c-d have a point in common (arcs on the same great circle are
// handled by the distances of their end points).
func arcsIntersect(a, b, c, d vec3) bool {
	n1, n2 := a.cross(b), c.cross(d)
	t := n1.cross(n2)
	tn := t.norm()
	if tn < geoEpsilon {
		return false
	}
	t = t.scale(1 / tn)
	onArc := func(s, from, to, n vec3) bool {
		return from.cross(s).dot(n) >= -geoEpsilon && s.cross(to).dot(n) >= -geoEpsilon
	}
	for _, s := range []vec3{t, t.scale(-1)} {
		if onArc(s, a, b, n1) && onArc(s, c, d, n2) {
			return true
		}
	}
	return false
}

// geoParts are the isolated points and the segments (of lines and rings) of a geometry, as unit vectors.
type geoParts struct {
	points   []vec3
	segments [][2]vec3
}

func (g *geoValue) parts() geoParts {
	var parts geoParts
	addLine := func(line []geoPosition) {
		for i := 0; i+1 < len(line); i++ {
			parts.segments = append(parts.segments, [2]vec3{toVec(line[i]), toVec(line[i+1])})
		}
	}
	for _, p := range g.points {
		parts.points = append(parts.points, toVec(p))
	}
	for _, line := range g.lines {
		addLine(line)
	}
	for _, poly := range g.polys {
		for _, ring := range poly {
			addLine(ring)
		}
	}
	return parts
}

// geoDistance returns the geodesic distance in meters between the closest points of two geometries, 0 if they
// intersect. With stopAt > 0, the search ends as soon as a distance of at most stopAt meters is found, which is all
// geoWithinDistance needs. The runtime grows with the product of the numbers of positions.
//
// Crossing segments are found on great circles (arcsIntersect), so a line from longitude 179 to -179 touches the point
// (180, 0). Only whether a geometry lies inside of a polygon is decided planar, like geoContains: a geometry which does
// not cross the boundary of a polygon is either completely inside or completely outside of it, so one position of each
// part is enough.
func geoDistance(a, b *geoValue, stopAt float64) float64 {
	if insidePolygons(a, b) || insidePolygons(b, a) {
		return 0
	}
	pa, pb := a.parts(), b.parts()
	stop := stopAt / EarthRadius
	best := math.Inf(1)
	consider := func(alpha float64) bool {
		if alpha < best {
			best = alpha
		}
		return best <= stop
	}
	for _, p := range pa.points {
		for _, q := range pb.points {
			if consider(angle(p, q)) {
				return best * EarthRadius
			}
		}
		for _, s := range pb.segments {
			if consider(pointSegmentAngle(p, s[0], s[1])) {
				return best * EarthRadius
			}
		}
	}
	for _, s := range pa.segments {
		for _, q := range pb.points {
			if consider(pointSegmentAngle(q, s[0], s[1])) {
				return best * EarthRadius
			}
		}
		for _, t := range pb.segments {
			if arcsIntersect(s[0], s[1], t[0], t[1]) {
				return 0
			}
			alpha := math.Min(
				math.Min(pointSegmentAngle(s[0], t[0], t[1]), pointSegmentAngle(s[1], t[0], t[1])),
				math.Min(pointSegmentAngle(t[0], s[0], s[1]), pointSegmentAngle(t[1], s[0], s[1])),
			)
			if consider(alpha) {
				return best * EarthRadius
			}
		}
	}
	return best * EarthRadius
}

// insidePolygons returns whether a part of g lies inside of (or on) a polygon of polys, planar.
func insidePolygons(g, polys *geoValue) bool {
	if len(polys.polys) == 0 {
		return false
	}
	inside := func(p geoPosition) bool {
		return geom.Intersects(geom.XY{X: p[0], Y: p[1]}.AsPoint().AsGeometry(), polys.planar)
	}
	for _, p := range g.points {
		if inside(p) {
			return true
		}
	}
	for _, line := range g.lines {
		if inside(line[0]) {
			return true
		}
	}
	for _, poly := range g.polys {
		if inside(poly[0][0]) {
			return true
		}
	}
	return false
}

// checkPolygonEdges rejects polygons with an edge which spans 180 degrees of longitude or more. The predicates read
// such an edge planar, the long way round (a polygon from longitude -170 to 170 is 340 degrees wide), but on the
// sphere it is the short great circle arc (20 degrees across the antimeridian), and an edge from -180 to 180 along a
// latitude has no length at all, so area, length and distance would not agree with geoContains. Lines are not
// affected: they have no inside, their segments are always the short arcs.
func checkPolygonEdges(geometries ...*geoValue) error {
	for _, g := range geometries {
		if err := checkEdges(g); err != nil {
			return err
		}
	}
	return nil
}

func checkEdges(g *geoValue) error {
	for _, poly := range g.polys {
		for _, ring := range poly {
			for i := 0; i+1 < len(ring); i++ {
				if math.Abs(ring[i+1][0]-ring[i][0]) >= 180 {
					return fmt.Errorf(
						"the polygon edge from longitude %s to %s spans 180 degrees or more, split the polygon at the antimeridian",
						fmtFloat(ring[i][0], 'f'), fmtFloat(ring[i+1][0], 'f'),
					)
				}
			}
		}
	}
	return nil
}

// geoLength returns the geodesic length in meters: of the lines of (multi) line strings and of the rings of (multi)
// polygons (their perimeter); points have no length.
func geoLength(g *geoValue) float64 {
	total := 0.0
	for _, s := range g.parts().segments {
		total += angle(s[0], s[1])
	}
	return total * EarthRadius
}

// geoArea returns the geodesic area in square meters of (multi) polygons, holes excluded; other geometries have no
// area.
func geoArea(g *geoValue) float64 {
	total := 0.0
	for _, poly := range g.polys {
		for i, ring := range poly {
			area := math.Abs(ringExcess(ring)) * EarthRadius * EarthRadius
			if i == 0 {
				total += area
			} else {
				total -= area
			}
		}
	}
	return math.Max(total, 0)
}

// ringExcess returns the signed spherical excess (area on the unit sphere) of a closed ring, summed per edge as the
// excess of the area between the edge and the equator: E = 2 atan(tan(dLon/2) (tan(lat1/2) + tan(lat2/2)) / (1 +
// tan(lat1/2) tan(lat2/2))). dLon is normalized to [-180, 180] degrees, so edges take the short way across the
// antimeridian.
func ringExcess(ring []geoPosition) float64 {
	sum := 0.0
	for i := 0; i+1 < len(ring); i++ {
		lon1, lat1 := ring[i][0]*math.Pi/180, ring[i][1]*math.Pi/180
		lon2, lat2 := ring[i+1][0]*math.Pi/180, ring[i+1][1]*math.Pi/180
		dLon := math.Remainder(lon2-lon1, 2*math.Pi)
		t1, t2 := math.Tan(lat1/2), math.Tan(lat2/2)
		sum += 2 * math.Atan2(math.Tan(dLon/2)*(t1+t2), 1+t1*t2)
	}
	return sum
}

func fmtFloat(f float64, format byte) string { return strconv.FormatFloat(f, format, -1, 64) }
