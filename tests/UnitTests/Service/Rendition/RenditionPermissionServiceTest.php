<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Rendition;

use App\Exception\Client403ForbiddenException;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Security\AuthProvider;
use App\Service\CapabilityService;
use App\Service\ElementAccessGuardService;
use App\Service\Rendition\RenditionPermissionService;
use App\Type\AccessType;
use App\Type\CapabilitySet;
use App\Type\Uuid;
use App\Type\Worker\JobScope;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[Small]
#[CoversClass(RenditionPermissionService::class)]
class RenditionPermissionServiceTest extends TestCase
{
    use ProphecyTrait;

    private const string ELEMENT = '02IiNr0G8viOVKjbsoLbAzNdbleW5NVJZSwLP';
    private const string OTHER_ELEMENT = '02IiNr0G8viOVKkRCAnGVctblMH1uQTu3OQ0v';

    /**
     * @param list<string> $capabilities
     */
    private function buildService(array $capabilities, ?JobScope $jobScope = null): RenditionPermissionService
    {
        $authProvider = $this->prophesize(AuthProvider::class);
        $authProvider->getUserId()->willReturn(Uuid::fromString(self::ELEMENT));
        $authProvider->getJobScope()->willReturn($jobScope);
        $capabilityService = $this->prophesize(CapabilityService::class);
        $capabilityService->getEffectiveCapabilities()->willReturn(new CapabilitySet($capabilities));
        $guard = $this->prophesize(ElementAccessGuardService::class);
        $guard->assertHasAccessToElement(Argument::any(), Argument::any(), AccessType::UPDATE)->shouldBeCalled();
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())->willReturn('http://example.com/error');

        return new RenditionPermissionService(
            $authProvider->reveal(),
            $capabilityService->reveal(),
            $guard->reveal(),
            new Client403ForbiddenExceptionFactory($urlGenerator->reveal()),
        );
    }

    /**
     * @return iterable<string, array{list<string>, string, bool}>
     */
    public static function capabilityCases(): iterable
    {
        yield 'no capability' => [[], 'thumbnail', false];
        yield 'all names' => [['rendition.write'], 'thumbnail', true];
        yield 'wildcard' => [['*'], 'thumbnail', true];
        yield 'the name' => [['rendition.write.thumbnail'], 'thumbnail', true];
        yield 'another name' => [['rendition.write.thumbnail'], 'thumbnail-small', false];
        yield 'prefix of the name' => [['rendition.write.thumb'], 'thumbnail', false];
        yield 'unrelated capability' => [['worker.define'], 'thumbnail', false];
    }

    /**
     * @param list<string> $capabilities
     */
    #[DataProvider('capabilityCases')]
    public function testCapabilities(array $capabilities, string $name, bool $allowed): void
    {
        $service = $this->buildService($capabilities);
        if (!$allowed) {
            $this->expectException(Client403ForbiddenException::class);
        }
        $service->assertMayWrite(Uuid::fromString(self::ELEMENT), $name);
        $this->addToAssertionCount(1);
    }

    public function testJobScopeNeedsNoCapabilityForItsElements(): void
    {
        $scope = new JobScope('job', 'worker', 1, Uuid::fromString(self::ELEMENT), [self::ELEMENT]);

        $this->buildService([], $scope)->assertMayWrite(Uuid::fromString(self::ELEMENT), 'thumbnail');
        $this->addToAssertionCount(1);
    }

    public function testJobScopeDoesNotApplyToOtherElements(): void
    {
        $scope = new JobScope('job', 'worker', 1, Uuid::fromString(self::ELEMENT), [self::ELEMENT]);

        $this->expectException(Client403ForbiddenException::class);
        $this->buildService([], $scope)->assertMayWrite(Uuid::fromString(self::OTHER_ELEMENT), 'thumbnail');
    }
}
