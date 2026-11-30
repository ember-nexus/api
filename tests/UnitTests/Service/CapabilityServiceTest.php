<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service;

use App\Exception\Client400BadContentException;
use App\Exception\Client403ForbiddenException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Security\AuthProvider;
use App\Service\CapabilityService;
use App\Service\UserRoleService;
use App\Type\CapabilitySet;
use App\Type\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[Small]
#[CoversClass(CapabilityService::class)]
class CapabilityServiceTest extends TestCase
{
    use ProphecyTrait;

    private const string USER_ID = '02IiNr0G8viOVKjLw41bTmqWXhQO5wSOGT8mk';
    private const string TOKEN_ID = '02IiNr0G8viOVKjn71oeH0BK5KarxzLjlnY4f';

    /**
     * @param list<string> $userCapabilities
     * @param list<string> $tokenCapabilities
     */
    private function buildService(
        bool $isAnonymousRequest,
        bool $hasToken,
        bool $isAnonymousUser,
        array $userCapabilities,
        array $tokenCapabilities,
    ): CapabilityService {
        $authProvider = $this->prophesize(AuthProvider::class);
        $authProvider->isAnonymous()->willReturn($isAnonymousRequest);
        $authProvider->getTokenId()->willReturn($hasToken ? Uuid::fromString(self::TOKEN_ID) : null);
        $authProvider->getUserId()->willReturn(Uuid::fromString(self::USER_ID));
        $authProvider->getTokenCapabilities()->willReturn($tokenCapabilities);

        $userRoleService = $this->prophesize(UserRoleService::class);
        $userRoleService->isAnonymousUser(Argument::any())->willReturn($isAnonymousUser);
        $userRoleService->getUserCapabilities(Argument::any())->willReturn(new CapabilitySet($userCapabilities));

        return $this->buildServiceFromMocks($authProvider->reveal(), $userRoleService->reveal());
    }

    private function buildServiceFromMocks(AuthProvider $authProvider, UserRoleService $userRoleService): CapabilityService
    {
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())->willReturn('https://example.com/error');

        return new CapabilityService(
            $authProvider,
            $userRoleService,
            new Client400BadContentExceptionFactory($urlGenerator->reveal()),
            new Client403ForbiddenExceptionFactory($urlGenerator->reveal()),
        );
    }

    public function testEffectiveCapabilitiesAreTheIntersectionOfTokenAndUser(): void
    {
        $service = $this->buildService(false, true, false, ['index.manage', 'role.assign'], ['index.manage', 'user.manage']);
        $this->assertSame(['index.manage'], $service->getEffectiveCapabilities()->toList());
    }

    public function testTokensWithoutCapabilitiesHaveNone(): void
    {
        $service = $this->buildService(false, true, false, ['*'], []);
        $this->assertTrue($service->getEffectiveCapabilities()->isEmpty());
        $this->assertFalse($service->hasEffectiveCapability('index.manage'));
    }

    public function testUserWithWildcardHasTheCapabilitiesOfTheToken(): void
    {
        $service = $this->buildService(false, true, false, ['*'], ['index.manage']);
        $this->assertSame(['index.manage'], $service->getEffectiveCapabilities()->toList());
        $this->assertTrue($service->hasEffectiveCapability('index.manage'));
        $this->assertFalse($service->hasEffectiveCapability('role.assign'));
    }

    public function testTokenCapabilitiesWhichTheUserLostAreNotEffective(): void
    {
        $service = $this->buildService(false, true, false, [], ['index.manage']);
        $this->assertTrue($service->getEffectiveCapabilities()->isEmpty());
    }

    public function testRequestsWithoutTokenHaveNoCapabilities(): void
    {
        $authProvider = $this->prophesize(AuthProvider::class);
        $authProvider->isAnonymous()->willReturn(true);
        $authProvider->getTokenId()->willReturn(null);
        $userRoleService = $this->prophesize(UserRoleService::class);
        $userRoleService->getUserCapabilities(Argument::any())->shouldNotBeCalled();

        $service = $this->buildServiceFromMocks($authProvider->reveal(), $userRoleService->reveal());
        $this->assertTrue($service->getEffectiveCapabilities()->isEmpty());
    }

    public function testAnonymousUserNeverHasCapabilitiesEvenWithManipulatedTokenAndRoles(): void
    {
        $authProvider = $this->prophesize(AuthProvider::class);
        $authProvider->isAnonymous()->willReturn(false);
        $authProvider->getTokenId()->willReturn(Uuid::fromString(self::TOKEN_ID));
        $authProvider->getUserId()->willReturn(Uuid::fromString(self::USER_ID));
        $authProvider->getTokenCapabilities()->willReturn(['index.manage']);
        $userRoleService = $this->prophesize(UserRoleService::class);
        $userRoleService->isAnonymousUser(Argument::any())->willReturn(true);
        $userRoleService->getUserCapabilities(Argument::any())->shouldNotBeCalled();

        $service = $this->buildServiceFromMocks($authProvider->reveal(), $userRoleService->reveal());
        $this->assertTrue($service->getEffectiveCapabilities()->isEmpty());
        $this->assertFalse($service->hasEffectiveCapability('index.manage'));
    }

    public function testValidRequestedTokenCapabilities(): void
    {
        $service = $this->buildService(false, true, false, ['index.manage', 'role.assign'], []);
        $this->assertSame([], $service->validateRequestedTokenCapabilities([], Uuid::fromString(self::USER_ID)));
        $this->assertSame(
            ['index.manage', 'role.assign'],
            $service->validateRequestedTokenCapabilities(['index.manage', 'role.assign', 'index.manage'], Uuid::fromString(self::USER_ID))
        );
    }

    public function testUserWithWildcardMayRequestEveryBuiltInCapability(): void
    {
        $service = $this->buildService(false, true, false, ['*'], []);
        $this->assertSame(
            ['user.manage', 'group.manage'],
            $service->validateRequestedTokenCapabilities(['user.manage', 'group.manage'], Uuid::fromString(self::USER_ID))
        );
    }

    public function testWildcardCanNotBeRequested(): void
    {
        $service = $this->buildService(false, true, false, ['*'], []);
        $this->expectException(Client400BadContentException::class);
        $service->validateRequestedTokenCapabilities(['*'], Uuid::fromString(self::USER_ID));
    }

    public function testUnknownCapabilityCanNotBeRequested(): void
    {
        $service = $this->buildService(false, true, false, ['*'], []);
        try {
            $service->validateRequestedTokenCapabilities(['index.*'], Uuid::fromString(self::USER_ID));
            $this->fail('Expected exception.');
        } catch (Client400BadContentException $exception) {
            $this->assertSame("Unknown capability 'index.*'.", $exception->getDetail());
        }
    }

    public function testCapabilitiesTheUserDoesNotHoldAreForbidden(): void
    {
        $service = $this->buildService(false, true, false, ['index.manage'], []);
        $this->expectException(Client403ForbiddenException::class);
        $service->validateRequestedTokenCapabilities(['index.manage', 'role.assign'], Uuid::fromString(self::USER_ID));
    }

    #[DataProvider('malformedProvider')]
    public function testMalformedRequestedCapabilitiesAreRejected(mixed $value): void
    {
        $service = $this->buildService(false, true, false, ['*'], []);
        $this->expectException(Client400BadContentException::class);
        $service->validateRequestedTokenCapabilities($value, Uuid::fromString(self::USER_ID));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function malformedProvider(): array
    {
        return [
            'string' => ['index.manage'],
            'null' => [null],
            'object' => [['index.manage' => true]],
            'list with int' => [['index.manage', 1]],
            'list with list' => [[['index.manage']]],
        ];
    }
}
