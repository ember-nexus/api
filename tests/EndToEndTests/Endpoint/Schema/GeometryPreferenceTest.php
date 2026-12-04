<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Schema;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * Geometries are returned as GeoJSON, or as WKT with `Prefer: geometry=wkt` (RFC 7240), for the whole response. The
 * ETag names the format if it is not the default one.
 */
class GeometryPreferenceTest extends BaseRequestTestCase
{
    use SchemaTestTrait;

    private const array POINT = ['type' => 'Point', 'coordinates' => [13.4, 52.5]];
    private const array AREA = ['type' => 'MultiPolygon', 'coordinates' => [[[[0.5, 0.5], [3.5, 0.5], [3.5, 3.5], [0.5, 0.5]]]]];
    private const string POINT_WKT = 'POINT (13.4 52.5)';
    private const string AREA_WKT = 'MULTIPOLYGON (((0.5 0.5, 3.5 0.5, 3.5 3.5, 0.5 0.5)))';

    /**
     * @return array{string, string, string} the type, the id of a parent and the id of its child with geometries
     */
    private function createElements(): array
    {
        $token = $this->getSchemaAdminToken();
        $type = $this->newLabel('Pref');
        $this->assertSame(201, $this->putSchema($type, ['mode' => 'partial', 'properties' => [
            'spot' => ['type' => 'point'],
            'graphSpot' => ['type' => 'point', 'storage' => 'graph'],
            'area' => ['type' => 'multipolygon'],
            'details' => ['type' => 'object', 'properties' => ['spot' => ['type' => 'point']]],
        ]])->getStatusCode());
        $parent = $this->getUuidFromLocation($this->runPostRequest('/', $token, ['type' => 'Data', 'data' => ['name' => 'parent']]));
        $response = $this->runPostRequest('/'.$parent, $token, ['type' => $type, 'data' => [
            'spot' => self::POINT_WKT,
            'graphSpot' => self::POINT,
            'area' => self::AREA,
            'details' => ['spot' => self::POINT],
            'name' => 'POINT (1 2)',
        ]]);
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return [$type, $parent, $this->getUuidFromLocation($response)];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function assertGeoJson(array $data): void
    {
        $this->assertEquals(self::POINT, $data['spot']);
        $this->assertEquals(self::POINT, $data['graphSpot']);
        $this->assertEquals(self::AREA, $data['area']);
        $this->assertEquals(['spot' => self::POINT], $data['details']);
        $this->assertSame('POINT (1 2)', $data['name']);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function assertWkt(array $data): void
    {
        $this->assertSame(self::POINT_WKT, $data['spot']);
        $this->assertSame(self::POINT_WKT, $data['graphSpot']);
        $this->assertSame(self::AREA_WKT, $data['area']);
        $this->assertSame(['spot' => self::POINT_WKT], $data['details']);
        $this->assertSame('POINT (1 2)', $data['name'], 'strings which are not defined as geometries are never touched');
    }

    private function assertVariesByPrefer(ResponseInterface $response): void
    {
        $vary = array_map('trim', explode(',', $response->getHeaderLine('Vary')));
        $this->assertContains('Prefer', $vary);
    }

    public function testElementIsReturnedInThePreferredFormat(): void
    {
        [, , $id] = $this->createElements();
        $token = $this->getSchemaAdminToken();

        $default = $this->runGetRequest('/'.$id, $token);
        $this->assertSame(200, $default->getStatusCode());
        $this->assertGeoJson($this->getBody($default)['data']);
        $this->assertFalse($default->hasHeader('Preference-Applied'));
        $this->assertVariesByPrefer($default);

        $geoJson = $this->runGetRequest('/'.$id, $token, ['Prefer' => 'geometry=geojson']);
        $this->assertGeoJson($this->getBody($geoJson)['data']);
        $this->assertSame('geometry=geojson', $geoJson->getHeaderLine('Preference-Applied'));

        $wkt = $this->runGetRequest('/'.$id, $token, ['Prefer' => 'geometry=wkt']);
        $this->assertSame(200, $wkt->getStatusCode());
        $this->assertWkt($this->getBody($wkt)['data']);
        $this->assertSame('geometry=wkt', $wkt->getHeaderLine('Preference-Applied'));
        $this->assertVariesByPrefer($wkt);

        $unknown = $this->runGetRequest('/'.$id, $token, ['Prefer' => 'geometry=gml, return=minimal']);
        $this->assertGeoJson($this->getBody($unknown)['data']);
        $this->assertFalse($unknown->hasHeader('Preference-Applied'));
    }

    public function testEtagNamesTheFormat(): void
    {
        [, , $id] = $this->createElements();
        $token = $this->getSchemaAdminToken();

        $etag = trim($this->runGetRequest('/'.$id, $token)->getHeaderLine('ETag'), '"');
        $this->assertNotSame('', $etag);
        $this->assertSame($etag, trim($this->runGetRequest('/'.$id, $token, ['Prefer' => 'geometry=geojson'])->getHeaderLine('ETag'), '"'));
        $this->assertSame($etag.'-wkt', trim($this->runGetRequest('/'.$id, $token, ['Prefer' => 'geometry=wkt'])->getHeaderLine('ETag'), '"'));

        $this->assertSame(304, $this->runGetRequest('/'.$id, $token, ['Prefer' => 'geometry=wkt', 'If-None-Match' => '"'.$etag.'-wkt"'])->getStatusCode());
        $this->assertSame(200, $this->runGetRequest('/'.$id, $token, ['Prefer' => 'geometry=wkt', 'If-None-Match' => '"'.$etag.'"'])->getStatusCode(), 'the GeoJSON representation is another one');
        $this->assertSame(200, $this->runGetRequest('/'.$id, $token, ['If-None-Match' => '"'.$etag.'-wkt"'])->getStatusCode());
        $this->assertSame(304, $this->runGetRequest('/'.$id, $token, ['If-None-Match' => '"'.$etag.'"'])->getStatusCode());

        $this->assertSame(204, $this->runPatchRequest('/'.$id, $token, ['name' => 'changed'], ['If-Match' => '"'.$etag.'-wkt"'])->getStatusCode(), 'all representations of the same state match');
        $this->assertSame(412, $this->runPatchRequest('/'.$id, $token, ['name' => 'again'], ['If-Match' => '"'.$etag.'-wkt"'])->getStatusCode());
    }

    public function testEtagOfElementsWithoutGeometriesNamesTheFormatToo(): void
    {
        $token = $this->getSchemaAdminToken();
        $id = $this->getUuidFromLocation($this->runPostRequest('/', $token, ['type' => 'Data', 'data' => ['name' => 'no geometries']]));

        $etag = trim($this->runGetRequest('/'.$id, $token)->getHeaderLine('ETag'), '"');

        $this->assertSame($etag.'-wkt', trim($this->runGetRequest('/'.$id, $token, ['Prefer' => 'geometry=wkt'])->getHeaderLine('ETag'), '"'));
    }

    public function testHeadRequestsAnswerLikeGetRequests(): void
    {
        [, $parent, $id] = $this->createElements();
        $token = $this->getSchemaAdminToken();

        foreach (['/'.$id, sprintf('/%s/children', $parent)] as $path) {
            $get = $this->runRequest('GET', $path, $token, headers: ['Prefer' => 'geometry=wkt']);
            $head = $this->runHeadRequest($path, $token, ['Prefer' => 'geometry=wkt']);

            $this->assertSame(200, $head->getStatusCode(), $path);
            $this->assertSame('', (string) $head->getBody());
            $this->assertSame('geometry=wkt', $head->getHeaderLine('Preference-Applied'), $path);
            $this->assertVariesByPrefer($head);
            $this->assertSame($get->getHeaderLine('ETag'), $head->getHeaderLine('ETag'), $path);
            $this->assertStringEndsWith('-wkt"', $head->getHeaderLine('ETag'), $path);
            $this->assertSame(304, $this->runHeadRequest($path, $token, ['Prefer' => 'geometry=wkt', 'If-None-Match' => $head->getHeaderLine('ETag')])->getStatusCode(), $path);

            $default = $this->runHeadRequest($path, $token);
            $this->assertFalse($default->hasHeader('Preference-Applied'), $path);
            $this->assertSame($head->getHeaderLine('ETag'), substr($default->getHeaderLine('ETag'), 0, -1).'-wkt"', $path);
        }
    }

    public function testCollectionsAreReturnedInThePreferredFormat(): void
    {
        [, $parent, $id] = $this->createElements();
        $token = $this->getSchemaAdminToken();

        $default = $this->runGetRequest(sprintf('/%s/children', $parent), $token);
        $wkt = $this->runGetRequest(sprintf('/%s/children', $parent), $token, ['Prefer' => 'geometry=wkt']);

        $this->assertSame(200, $wkt->getStatusCode());
        $this->assertVariesByPrefer($wkt);
        $this->assertSame('geometry=wkt', $wkt->getHeaderLine('Preference-Applied'));
        $this->assertGeoJson($this->findElement($this->getBody($default)['nodes'], $id)['data']);
        $this->assertWkt($this->findElement($this->getBody($wkt)['nodes'], $id)['data']);
        $etag = trim($default->getHeaderLine('ETag'), '"');
        if ('' !== $etag) {
            $this->assertSame($etag.'-wkt', trim($wkt->getHeaderLine('ETag'), '"'));
        }
    }

    public function testHydratedSearchResultsAreReturnedInThePreferredFormat(): void
    {
        [$type, , $id] = $this->createElements();
        $token = $this->getSchemaAdminToken();
        $search = ['steps' => [
            ['type' => 'elasticsearch-query-dsl-mixin', 'query' => ['ids' => ['values' => [$id]]], 'parameters' => ['nodeTypes' => [$type]]],
            ['type' => 'element-hydration'],
        ]];

        $results = [];
        // the search document is written shortly after the element
        for ($attempt = 0; $attempt < 10 && [] === $results; ++$attempt) {
            $response = $this->runPostRequest('/search', $token, $search, ['Prefer' => 'geometry=wkt']);
            $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
            $results = $this->getBody($response)['results'];
            if ([] === $results) {
                usleep(300_000);
            }
        }

        $this->assertSame('geometry=wkt', $response->getHeaderLine('Preference-Applied'));
        $this->assertWkt($this->findElement($results, $id)['data']);
        $default = $this->getBody($this->runPostRequest('/search', $token, $search))['results'];
        $this->assertGeoJson($this->findElement($default, $id)['data']);
    }

    public function testOtherEndpointsIgnoreThePreference(): void
    {
        [$type] = $this->createElements();

        $response = $this->runGetRequest('/schema/'.$type, $this->getSchemaAdminToken(), ['Prefer' => 'geometry=wkt']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertFalse($response->hasHeader('Preference-Applied'));
    }

    /**
     * @param list<array<string, mixed>> $elements
     *
     * @return array<string, mixed>
     */
    private function findElement(array $elements, string $id): array
    {
        foreach ($elements as $element) {
            if ($element['id'] === $id) {
                return $element;
            }
        }
        $this->fail(sprintf('Element %s is not part of the response.', $id));
    }
}
