<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service;

use App\Security\AuthProvider;
use App\Service\CapabilityReadAccessService;
use App\Service\CapabilityService;
use App\Type\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;

#[Small]
#[CoversClass(CapabilityReadAccessService::class)]
class CapabilityReadAccessServiceTest extends TestCase
{
    use ProphecyTrait;

    /**
     * @param list<string> $capabilities
     */
    private function createService(Uuid $currentUserId, array $capabilities): CapabilityReadAccessService
    {
        $authProvider = $this->prophesize(AuthProvider::class);
        $authProvider->getUserId()->willReturn($currentUserId);
        $capabilityService = $this->prophesize(CapabilityService::class);
        foreach (['user.manage', 'group.manage'] as $capability) {
            $capabilityService->hasEffectiveCapability($capability)->willReturn(in_array($capability, $capabilities, true));
        }

        return new CapabilityReadAccessService($authProvider->reveal(), $capabilityService->reveal());
    }

    public function testEachCapabilityMakesItsLabelReadable(): void
    {
        $userId = Uuid::generate();

        $this->assertSame([], $this->createService($userId, [])->getReadableLabels($userId));
        $this->assertSame(['User'], $this->createService($userId, ['user.manage'])->getReadableLabels($userId));
        $this->assertSame(['Group'], $this->createService($userId, ['group.manage'])->getReadableLabels($userId));
        $this->assertSame(['User', 'Group'], $this->createService($userId, ['user.manage', 'group.manage'])->getReadableLabels($userId));
    }

    public function testOnlyTheCurrentUserReadsThroughTheCapabilitiesOfTheToken(): void
    {
        $userId = Uuid::generate();
        $service = $this->createService($userId, ['user.manage']);

        $this->assertTrue($service->canReadLabel($userId, 'User'));
        $this->assertFalse($service->canReadLabel($userId, 'Token'), 'tokens stay visible to their user only');
        $this->assertFalse($service->canReadLabel($userId, null));
        $this->assertSame([], $service->getReadableLabels(Uuid::generate()), 'the access of other principals is never extended');
    }
}
