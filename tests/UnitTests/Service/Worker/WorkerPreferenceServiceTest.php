<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Worker;

use App\Service\Worker\WorkerPreferenceService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

#[Small]
#[CoversClass(WorkerPreferenceService::class)]
class WorkerPreferenceServiceTest extends TestCase
{
    /**
     * @return array<string, array{string|null, bool}>
     */
    public static function headers(): array
    {
        return [
            'no header' => [null, false],
            'deferred' => ['workers=deferred', true],
            'among others' => ['respond-async, workers=deferred; foo=bar, geometry=wkt', true],
            'case insensitive' => ['Workers=Deferred', true],
            'quoted' => ['workers="deferred"', true],
            'other value' => ['workers=inline', false],
            'other preference' => ['geometry=wkt', false],
        ];
    }

    #[DataProvider('headers')]
    public function testDeferredIsRequestedByThePreference(?string $header, bool $expected): void
    {
        $request = new Request();
        if (null !== $header) {
            $request->headers->set('Prefer', $header);
        }
        $requestStack = new RequestStack();
        $requestStack->push($request);

        self::assertSame($expected, (new WorkerPreferenceService($requestStack))->isDeferredRequested());
    }

    public function testWithoutRequestNothingIsRequested(): void
    {
        self::assertFalse((new WorkerPreferenceService(new RequestStack()))->isDeferredRequested());
    }

    public function testPreferenceAppliedIsOnlySetAfterItWasApplied(): void
    {
        $service = new WorkerPreferenceService(new RequestStack());
        self::assertNull($service->getPreferenceApplied());
        $service->markApplied();
        self::assertSame('workers=deferred', $service->getPreferenceApplied());
        $service->reset();
        self::assertNull($service->getPreferenceApplied());
    }
}
