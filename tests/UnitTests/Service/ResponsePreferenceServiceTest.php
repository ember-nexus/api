<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service;

use App\Service\ResponsePreferenceService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

#[Small]
#[CoversClass(ResponsePreferenceService::class)]
class ResponsePreferenceServiceTest extends TestCase
{
    /**
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function headerProvider(): iterable
    {
        yield 'empty' => ['', []];
        yield 'single' => ['geometry=wkt', ['geometry' => 'wkt']];
        yield 'case and whitespace' => [' Geometry = "WKT" ', ['geometry' => 'wkt']];
        yield 'parameters are ignored' => ['geometry=wkt; foo=bar', ['geometry' => 'wkt']];
        yield 'several preferences' => ['respond-async, geometry=geojson, wait=10', ['respond-async' => '', 'geometry' => 'geojson', 'wait' => '10']];
        yield 'first instance wins' => ['geometry=wkt, geometry=geojson', ['geometry' => 'wkt']];
    }

    /**
     * @param array<string, string> $expected
     */
    #[DataProvider('headerProvider')]
    public function testParse(string $header, array $expected): void
    {
        $this->assertSame($expected, ResponsePreferenceService::parse($header));
    }

    /**
     * @return iterable<string, array{list<string>, string, string|null, list<string>}>
     */
    public static function requestProvider(): iterable
    {
        yield 'no header' => [[], 'geojson', null, []];
        yield 'geojson' => [['geometry=geojson'], 'geojson', 'geometry=geojson', []];
        yield 'wkt' => [['geometry=wkt'], 'wkt', 'geometry=wkt', ['wkt']];
        yield 'unknown value is ignored' => [['geometry=gml'], 'geojson', null, []];
        yield 'other preferences are ignored' => [['return=minimal'], 'geojson', null, []];
        yield 'several headers' => [['return=minimal', 'geometry=wkt'], 'wkt', 'geometry=wkt', ['wkt']];
    }

    /**
     * @param list<string> $headers
     * @param list<string> $variants
     */
    #[DataProvider('requestProvider')]
    public function testApplyFromRequest(array $headers, string $format, ?string $applied, array $variants): void
    {
        $request = new Request();
        if ([] !== $headers) {
            $request->headers->set('Prefer', $headers);
        }
        $service = new ResponsePreferenceService();

        $service->applyFromRequest($request);

        $this->assertSame($format, $service->getGeometryFormat());
        $this->assertSame($applied, $service->getPreferenceApplied());
        $this->assertSame($variants, $service->getEtagVariants());
    }
}
