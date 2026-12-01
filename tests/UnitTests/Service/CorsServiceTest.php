<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service;

use App\Controller\Element\GetElementController;
use App\Controller\File\GetElementFileController;
use App\Controller\Upload\PatchUploadController;
use App\Service\CorsService;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(CorsService::class)]
class CorsServiceTest extends TestCase
{
    private function createService(?array $allowedOrigins): CorsService
    {
        return new CorsService((new EmberNexusConfiguration())->setCorsAllowedOrigins($allowedOrigins));
    }

    /**
     * @return array<string, array{?array, ?string, ?string}>
     */
    public static function allowOriginProvider(): array
    {
        return [
            'parrot mode echoes the origin' => [null, 'https://app.example.com', 'https://app.example.com'],
            'parrot mode without origin' => [null, null, '*'],
            'wildcard' => [['*'], 'https://app.example.com', '*'],
            'wildcard without origin' => [['*'], null, '*'],
            'wildcard within list' => [['https://a.example.com', '*'], 'https://b.example.com', '*'],
            'listed origin' => [['https://a.example.com', 'https://b.example.com'], 'https://b.example.com', 'https://b.example.com'],
            'unlisted origin' => [['https://a.example.com'], 'https://evil.example.com', null],
            'listed origins without origin' => [['https://a.example.com'], null, null],
            'origins are compared exactly' => [['https://a.example.com'], 'https://a.example.com.evil.com', null],
        ];
    }

    #[DataProvider('allowOriginProvider')]
    public function testGetAllowOrigin(?array $allowedOrigins, ?string $requestOrigin, ?string $expected): void
    {
        $this->assertSame($expected, $this->createService($allowedOrigins)->getAllowOrigin($requestOrigin));
    }

    public function testControllerWithoutAttributesOnlyAllowsBaseHeaders(): void
    {
        $service = $this->createService(null);

        $this->assertSame(['Authorization', 'Content-Type'], $service->getAllowedRequestHeaders(null));
        $this->assertSame([], $service->getExposedHeaders(null));
        $this->assertSame(['Authorization', 'Content-Type'], $service->getAllowedRequestHeaders('does-not-exist'));
        $this->assertSame(['Authorization', 'Content-Type'], $service->getAllowedRequestHeaders('App\\DoesNotExist::method'));
    }

    public function testEtagEndpointsAllowConditionalHeadersAndExposeEtag(): void
    {
        $service = $this->createService(null);
        $controller = GetElementController::class.'::getElement';

        $this->assertSame(['Authorization', 'Content-Type', 'If-Match', 'If-None-Match', 'Prefer'], $service->getAllowedRequestHeaders($controller));
        $this->assertSame(['ETag', 'Preference-Applied'], $service->getExposedHeaders($controller));
    }

    public function testEndpointAttributeHeadersAreAddedToTheBaseHeaders(): void
    {
        $service = $this->createService(null);
        $controller = GetElementFileController::class.'::getElementFile';

        $this->assertSame(
            ['Authorization', 'Content-Type', 'If-Match', 'If-None-Match', 'Range', 'If-Range'],
            $service->getAllowedRequestHeaders($controller)
        );
        $this->assertSame(
            ['ETag', 'Accept-Ranges', 'Content-Disposition', 'Content-Range', 'Repr-Digest'],
            $service->getExposedHeaders($controller)
        );
    }

    public function testHeadersOfOneEndpointAreNotUsedByOtherEndpoints(): void
    {
        $service = $this->createService(null);

        $this->assertNotContains('Upload-Offset', $service->getAllowedRequestHeaders(GetElementController::class.'::getElement'));
        $this->assertContains('Upload-Offset', $service->getAllowedRequestHeaders(PatchUploadController::class.'::patchUpload'));
        $this->assertNotContains('Upload-Offset', $service->getExposedHeaders(GetElementController::class.'::getElement'));
        $this->assertContains('Upload-Offset', $service->getExposedHeaders(PatchUploadController::class.'::patchUpload'));
    }

    public function testNoHeaderIsAWildcard(): void
    {
        $service = $this->createService(null);
        foreach ([GetElementController::class.'::getElement', GetElementFileController::class.'::getElementFile', PatchUploadController::class.'::patchUpload'] as $controller) {
            $this->assertNotContains('*', $service->getAllowedRequestHeaders($controller));
            $this->assertNotContains('*', $service->getExposedHeaders($controller));
        }
    }
}
