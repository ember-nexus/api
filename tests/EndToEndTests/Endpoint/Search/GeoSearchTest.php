<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Search;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * Geospatial searches against the reference dataset scenario `endpoint.search.geo` (venues with points and delivery
 * zones with polygons in Berlin), with the geo functions of Expr in the expressions of search steps.
 */
class GeoSearchTest extends BaseRequestTestCase
{
    private const string TOKEN = 'secret-token:eIRHwVWnKyRR6JVipo5BBc';
    private const array POSITION = ['type' => 'Point', 'coordinates' => [13.3777, 52.5163]];
    private const array NEAREST_VENUES = ['Brandenburg Gate', 'Reichstag Building', 'Checkpoint Charlie', 'Museum Island', 'Berlin TV Tower'];

    /**
     * @param list<array<string, mixed>> $steps
     */
    private function search(array $steps): ResponseInterface
    {
        return $this->runPostRequest('/search', self::TOKEN, ['steps' => $steps]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function hydrated(ResponseInterface $response): array
    {
        $this->assertIsSearchResultResponse($response);

        return $this->getBody($response)['results'];
    }

    /**
     * @param list<array<string, mixed>> $elements
     *
     * @return list<string>
     */
    private function names(array $elements): array
    {
        return array_map(static fn (array $element): string => (string) $element['data']['name'], $elements);
    }

    public function testGeoFunctionsInElasticsearchQueryExpressionsFindTheNearestPoints(): void
    {
        $response = $this->search([
            [
                'type' => 'elasticsearch-query-dsl-mixin',
                'query' => [
                    'query' => ['geo_distance' => ['distance' => '3km', 'location' => '{{ [geoLon(position), geoLat(position)] }}']],
                    'sort' => [['_geo_distance' => ['location' => '{{ [geoLon(position), geoLat(position)] }}', 'order' => 'asc', 'unit' => 'm']]],
                ],
                'parameters' => ['nodeTypes' => ['Venue'], 'position' => self::POSITION],
            ],
            ['type' => 'element-hydration'],
        ]);

        $elements = $this->hydrated($response);
        // the memorial of another user is close as well, but not accessible; Tempelhof Field and Sanssouci are too far
        $this->assertSame(self::NEAREST_VENUES, $this->names($elements));
        $distances = array_map(static fn (array $element): float => (float) $element['metadata']['sort'][0], $elements);
        $sorted = $distances;
        sort($sorted);
        $this->assertSame($sorted, $distances);
        $this->assertLessThan(50, $distances[0]);
        $this->assertLessThan(3000, $distances[4]);
        // the hydrated values come from the primary database, as GeoJSON
        $this->assertSame(['type' => 'Point', 'coordinates' => [13.377704, 52.516275]], $elements[0]['data']['location']);
    }

    public function testBoundingBoxOfAGeometryAsQuery(): void
    {
        $mitte = ['type' => 'Polygon', 'coordinates' => [[[13.36, 52.5], [13.42, 52.5], [13.42, 52.53], [13.36, 52.53], [13.36, 52.5]]]];
        $response = $this->search([
            [
                'type' => 'elasticsearch-query-dsl-mixin',
                'query' => [
                    'query' => ['geo_bounding_box' => ['location' => [
                        'top_left' => '{{ [geoBbox(zone)[0], geoBbox(zone)[3]] }}',
                        'bottom_right' => '{{ [geoBbox(zone)[2], geoBbox(zone)[1]] }}',
                    ]]],
                    'sort' => [['name.keyword' => 'asc']],
                ],
                'parameters' => ['nodeTypes' => ['Venue'], 'zone' => $mitte],
            ],
            ['type' => 'element-hydration'],
        ]);

        $expected = self::NEAREST_VENUES;
        sort($expected);
        $this->assertSame($expected, $this->names($this->hydrated($response)));
    }

    public function testPolygonsWhichContainAPoint(): void
    {
        $response = $this->search([
            [
                'type' => 'elasticsearch-query-dsl-mixin',
                'query' => [
                    'query' => ['geo_shape' => ['area' => ['shape' => '{{ geoPoint(13.390372, 52.507541) }}', 'relation' => 'contains']]],
                    'sort' => [['name.keyword' => 'asc']],
                ],
                'parameters' => ['nodeTypes' => ['DeliveryZone']],
            ],
            ['type' => 'element-hydration'],
        ]);

        // the inner ring has the point in its hole, the zone of the other user is not accessible
        $elements = $this->hydrated($response);
        $this->assertSame(['Kreuzberg', 'Mitte'], $this->names($elements));
        $this->assertSame('Polygon', $elements[0]['data']['area']['type']);
    }

    public function testGeoFunctionsSelectTheElementsWhichAreHydratedFromThePrimaryDatabases(): void
    {
        $ids = [];
        foreach ($this->hydrated($this->search([
            ['type' => 'elasticsearch-query-dsl-mixin', 'query' => ['exists' => ['field' => 'location']], 'parameters' => ['nodeTypes' => ['Venue'], 'pageSize' => 50]],
            ['type' => 'element-hydration'],
        ])) as $element) {
            $ids[] = ['id' => $element['id'], 'location' => $element['data']['location']];
        }
        $this->assertCount(7, $ids);

        $response = $this->search([[
            'type' => 'element-hydration',
            'query' => ['elementIds' => '{{ map(filter(candidates, {geoWithinDistance(.location, center, 1500)}), {.id}) }}'],
            'parameters' => ['candidates' => $ids, 'center' => self::POSITION],
        ]]);

        $names = $this->names($this->hydrated($response));
        sort($names);
        $this->assertSame(['Brandenburg Gate', 'Checkpoint Charlie', 'Reichstag Building'], $names);
    }

    public function testInvalidGeometriesInSearchExpressionsAreReported(): void
    {
        $response = $this->search([[
            'type' => 'elasticsearch-query-dsl-mixin',
            'query' => ['geo_shape' => ['area' => ['shape' => '{{ geoPoint(200, 0) }}']]],
            'parameters' => ['nodeTypes' => ['DeliveryZone']],
        ]]);

        $this->assertIsProblemResponse($response, 400);
        $this->assertStringContainsString('the longitude 200 is outside of [-180, 180]', (string) $this->getBody($response)['detail']);
    }
}
