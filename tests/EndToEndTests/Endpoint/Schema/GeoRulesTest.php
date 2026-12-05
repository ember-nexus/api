<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Schema;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * Schema rules can use the geo functions of Expr (lib/Expr/geo.go). Rules see geo values as GeoJSON, also if the
 * request sent WKT.
 */
class GeoRulesTest extends BaseRequestTestCase
{
    use SchemaTestTrait;

    private const array AREA = ['type' => 'Polygon', 'coordinates' => [[[13.37, 52.51], [13.39, 52.51], [13.39, 52.52], [13.37, 52.52], [13.37, 52.51]]]];
    private const array INSIDE = ['type' => 'Point', 'coordinates' => [13.377704, 52.516275]];
    private const array OUTSIDE = ['type' => 'Point', 'coordinates' => [13.409419, 52.520803]];

    /**
     * @param list<array<string, string>> $rules
     */
    private function typeWithGeoRules(array $rules): string
    {
        $type = $this->newLabel('GeoRule');
        $response = $this->putSchema($type, ['mode' => 'partial', 'properties' => [
            'area' => ['type' => 'polygon'],
            'location' => ['type' => 'point'],
        ], 'rules' => $rules]);
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return $type;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function create(string $type, array $data): ResponseInterface
    {
        return $this->runPostRequest('/', $this->getAdminWithoutCapabilityToken(), ['type' => $type, 'data' => $data]);
    }

    public function testRuleWithGeoFunctionsAcceptsValidAndRejectsInvalidWrites(): void
    {
        $type = $this->typeWithGeoRules([[
            'name' => 'location-in-area',
            'expression' => "document.location == nil || document.area == nil || geoContains(document.area, document.location) ? true : 'the location must be inside of the area'",
        ]]);
        $token = $this->getAdminWithoutCapabilityToken();

        $response = $this->create($type, ['area' => self::AREA, 'location' => self::INSIDE]);
        $this->assertIsCreatedResponse($response);
        $id = $this->getUuidFromLocation($response);

        $rejected = $this->create($type, ['area' => self::AREA, 'location' => self::OUTSIDE]);
        $this->assertIsProblemResponse($rejected, 400);
        $this->assertStringContainsString('the location must be inside of the area', (string) $this->getBody($rejected)['detail']);

        // updates are checked against the state after the write
        $this->assertIsProblemResponse($this->runPatchRequest('/'.$id, $token, ['location' => self::OUTSIDE]), 400);
        $this->assertSame(204, $this->runPatchRequest('/'.$id, $token, ['location' => ['type' => 'Point', 'coordinates' => [13.38, 52.515]]])->getStatusCode());
        $this->assertEquals([13.38, 52.515], $this->getBody($this->runGetRequest('/'.$id, $token))['data']['location']['coordinates']);
    }

    public function testRulesCanMeasureGeometries(): void
    {
        $type = $this->typeWithGeoRules([
            ['name' => 'small-area', 'expression' => 'document.area == nil || geoArea(document.area) < 2000000'],
            ['name' => 'near-the-gate', 'expression' => 'document.location == nil || geoWithinDistance(document.location, geoPoint(13.377704, 52.516275), 1000)'],
        ]);

        $this->assertIsCreatedResponse($this->create($type, ['area' => self::AREA, 'location' => self::INSIDE]));
        // about 1.13 km² are allowed, a 1 x 1 degree square is not
        $response = $this->create($type, ['area' => ['type' => 'Polygon', 'coordinates' => [[[13, 52], [14, 52], [14, 53], [13, 53], [13, 52]]]]]);
        $this->assertIsProblemResponse($response, 400);
        $this->assertStringContainsString("rule 'small-area'", (string) $this->getBody($response)['detail']);
        // the TV tower is about 2.2 km away
        $response = $this->create($type, ['location' => self::OUTSIDE]);
        $this->assertIsProblemResponse($response, 400);
        $this->assertStringContainsString("rule 'near-the-gate'", (string) $this->getBody($response)['detail']);
    }

    public function testInvalidGeometriesInRulesFailTheWrite(): void
    {
        // the API accepts the self-intersecting polygon (it checks structure and ranges), the geo functions do not
        $type = $this->typeWithGeoRules([['name' => 'area', 'expression' => 'document.area == nil || geoArea(document.area) > 0']]);

        $response = $this->create($type, ['area' => ['type' => 'Polygon', 'coordinates' => [[[0, 0], [1, 1], [1, 0], [0, 1], [0, 0]]]]]);

        $this->assertIsProblemResponse($response, 400);
        $this->assertStringContainsString("rule 'area'", (string) $this->getBody($response)['detail']);
    }

    public function testTypeErrorsOfGeoFunctionsAreFoundWhenTheSchemaIsSaved(): void
    {
        $response = $this->putSchema($this->newLabel('GeoRule'), ['mode' => 'auto', 'rules' => [
            ['name' => 'wrong', 'expression' => 'geoArea("POLYGON ((0 0, 1 0, 1 1, 0 0))") > 0'],
        ]]);

        $this->assertIsProblemResponse($response, 400);
        $this->assertStringContainsString('geoArea', (string) $this->getBody($response)['detail']);
    }

    public function testWktInputIsSeenAsGeoJsonByRulesAndReturnedAsWktOnRequest(): void
    {
        $type = $this->typeWithGeoRules([
            ['name' => 'geojson', 'expression' => "document.location == nil || geoType(document.location) == 'Point' && document.location.type == 'Point'"],
            ['name' => 'round-trip', 'expression' => "document.location == nil || geoToWkt(document.location) == 'POINT (13.4 52.5)' || geoToWkt(document.location) == 'POINT (13.5 52.5)'"],
            ['name' => 'wkt-functions', 'expression' => "document.area == nil || geoContains(document.area, geoFromWkt('POINT (13.38 52.515)'))"],
        ]);
        $token = $this->getAdminWithoutCapabilityToken();

        $response = $this->create($type, ['location' => 'POINT (13.4 52.5)', 'area' => 'POLYGON ((13.37 52.51, 13.39 52.51, 13.39 52.52, 13.37 52.52, 13.37 52.51))']);
        $this->assertIsCreatedResponse($response);
        $id = $this->getUuidFromLocation($response);
        $this->assertIsProblemResponse($this->create($type, ['location' => 'POINT (1 2)']), 400);

        $geoJson = $this->getBody($this->runGetRequest('/'.$id, $token))['data'];
        $this->assertEquals(['type' => 'Point', 'coordinates' => [13.4, 52.5]], $geoJson['location']);
        $wkt = $this->runGetRequest('/'.$id, $token, ['Prefer' => 'geometry=wkt']);
        $this->assertSame('geometry=wkt', $wkt->getHeaderLine('Preference-Applied'));
        $this->assertSame('POINT (13.4 52.5)', $this->getBody($wkt)['data']['location']);
        $this->assertSame('POLYGON ((13.37 52.51, 13.39 52.51, 13.39 52.52, 13.37 52.52, 13.37 52.51))', $this->getBody($wkt)['data']['area']);

        // the WKT of a response can be written back, the rules see the same geometry again
        $this->assertSame(204, $this->runPatchRequest('/'.$id, $token, ['location' => 'POINT (13.5 52.5)'])->getStatusCode());
        $this->assertSame('POINT (13.5 52.5)', $this->getBody($this->runGetRequest('/'.$id, $token, ['Prefer' => 'geometry=wkt']))['data']['location']);
    }
}
