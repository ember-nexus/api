<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service;

use App\Service\CapabilityService;
use App\Service\ElementTypeService;
use App\Service\ManagedNodeAccessService;
use App\Type\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;

#[Small]
#[CoversClass(ManagedNodeAccessService::class)]
class ManagedNodeAccessServiceTest extends TestCase
{
    use ProphecyTrait;

    /**
     * @return iterable<string, array{bool, string|null, bool}>
     */
    public static function cases(): iterable
    {
        yield 'capability and schema' => [true, 'Schema', true];
        yield 'capability and revision' => [true, 'SchemaRevision', true];
        yield 'capability and migration' => [true, 'Migration', true];
        yield 'capability and ordinary node' => [true, 'Data', false];
        yield 'capability and unknown element' => [true, null, false];
        yield 'no capability and schema' => [false, 'Schema', false];
    }

    #[DataProvider('cases')]
    public function testHoldsCapabilityOverNode(bool $hasCapability, ?string $label, bool $expected): void
    {
        $id = Uuid::generate();
        $capabilityService = $this->prophesize(CapabilityService::class);
        $capabilityService->hasEffectiveCapability('schema.manage')->willReturn($hasCapability);
        $elementTypeService = $this->prophesize(ElementTypeService::class);
        $elementTypeService->resolveNodeLabel($id)->willReturn($label);

        $service = new ManagedNodeAccessService($elementTypeService->reveal(), $capabilityService->reveal());

        $this->assertSame($expected, $service->holdsCapabilityOverNode($id));
    }
}
