<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service;

use App\Exception\Client400BadContentException;
use App\Exception\Client403ForbiddenException;
use App\Exception\Client404NotFoundException;
use App\Exception\Client409ConflictException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Factory\Type\RedisKeyFactory;
use App\Service\ElementManager;
use App\Service\ElementRequestLockService;
use App\Service\UserRoleService;
use App\Type\CapabilitySet;
use App\Type\NodeElement;
use App\Type\Uuid;
use EmberNexusBundle\DependencyInjection\Configuration;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use MongoDB\Model\BSONDocument;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Stringable;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[Small]
#[CoversClass(UserRoleService::class)]
class UserRoleServiceTest extends TestCase
{
    use ProphecyTrait;

    private const string ANONYMOUS_ID = '02IiNr0GOoKiPMLSxpKrArvUWmaEqZ5h7Uybr';
    private const string USER_ID = '02IiNr0G8viOVKjLw41bTmqWXhQO5wSOGT8mk';
    private const string OTHER_USER_ID = '02IiNr0G8viOVKjzAMjHS4DASb93nrGVPG8KU';
    private const string CACHE_KEY = 'user-roles:'.self::USER_ID;

    /**
     * @var list<array{string, string, array<string, mixed>}>
     */
    private array $logs = [];
    private ObjectProphecy $elementManager;
    private ObjectProphecy $redis;
    private ObjectProphecy $lockService;
    private ?NodeElement $userNode = null;

    protected function setUp(): void
    {
        $this->logs = [];
        $this->userNode = $this->buildUserNode(self::USER_ID);
    }

    private function buildUserNode(string $id, mixed $roles = null): NodeElement
    {
        $node = (new NodeElement())->setId(Uuid::fromString($id))->setLabel('User')->addProperty('email', 'test@example.com');
        if (null !== $roles) {
            $node->addProperty('_roles', $roles);
        }

        return $node;
    }

    /**
     * @param array<string, mixed>|null $roles
     */
    private function buildService(?array $roles = null, bool $locked = false): UserRoleService
    {
        $config = [];
        if (null !== $roles) {
            $config['roles'] = $roles;
        }
        $emberNexusConfiguration = EmberNexusConfiguration::createFromConfiguration(
            (new Processor())->processConfiguration(new Configuration(), [$config])
        );

        $this->elementManager = $this->prophesize(ElementManager::class);
        $this->elementManager->getNode(Argument::any())->will(static function (): ?NodeElement {
            return null;
        });
        if (null !== $this->userNode) {
            $this->elementManager->getNode(Argument::that(static fn ($id) => self::USER_ID === $id->toString()))->willReturn($this->userNode);
        }
        $this->elementManager->getNode(Argument::that(static fn ($id) => self::ANONYMOUS_ID === $id->toString()))->willReturn($this->buildUserNode(self::ANONYMOUS_ID));
        $this->elementManager->merge(Argument::any())->willReturn($this->elementManager->reveal());
        $this->elementManager->flush()->willReturn($this->elementManager->reveal());

        $this->redis = $this->prophesize(Client::class);
        $this->redis->get(Argument::any())->willReturn(null);
        $this->redis->set(Argument::cetera())->willReturn('OK');
        $this->redis->del(Argument::any())->willReturn(1);

        $this->lockService = $this->prophesize(ElementRequestLockService::class);
        $this->lockService->acquire(Argument::any())->willReturn($locked ? null : 'lock-token');
        $this->lockService->release(Argument::cetera())->will(static function (): void {});

        $bag = $this->prophesize(ParameterBagInterface::class);
        $bag->get('anonymousUserUUID')->willReturn(self::ANONYMOUS_ID);

        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())->willReturn('https://example.com/error');

        $logs = &$this->logs;
        $logger = new class($logs) extends AbstractLogger implements LoggerInterface {
            /**
             * @param list<array{string, string, array<string, mixed>}> $logs
             */
            public function __construct(private array &$logs)
            {
            }

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->logs[] = [(string) $level, (string) $message, $context];
            }
        };

        return new UserRoleService(
            $this->elementManager->reveal(),
            $this->lockService->reveal(),
            $emberNexusConfiguration,
            $this->redis->reveal(),
            new RedisKeyFactory(),
            $bag->reveal(),
            $logger,
            new Client400BadContentExceptionFactory($urlGenerator->reveal()),
            new Client403ForbiddenExceptionFactory($urlGenerator->reveal()),
            new Client404NotFoundExceptionFactory($urlGenerator->reveal()),
            new Client409ConflictExceptionFactory($urlGenerator->reveal()),
            $this->prophesize(Server500LogicErrorExceptionFactory::class)->reveal(),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function roles(): array
    {
        return [
            'admin' => ['capabilities' => ['*']],
            'manager' => ['capabilities' => ['role.assign']],
            'indexer' => ['capabilities' => ['index.manage']],
        ];
    }

    /**
     * @return list<array{role: string, issuer: string, assigned: string}>
     */
    private function storedRoles(): array
    {
        $this->assertNotNull($this->userNode);
        $roles = $this->userNode->getProperty('_roles');
        $this->assertIsArray($roles);

        return $roles;
    }

    public function testIsAnonymousUser(): void
    {
        $service = $this->buildService();
        $this->assertTrue($service->isAnonymousUser(Uuid::fromString(self::ANONYMOUS_ID)));
        $this->assertFalse($service->isAnonymousUser(Uuid::fromString(self::USER_ID)));
    }

    public function testUsersWithoutRolesHaveNoAssignmentsAndTheResultIsCached(): void
    {
        $service = $this->buildService();
        $this->redis->set(self::CACHE_KEY, '[]', 'EX', UserRoleService::CACHE_LIFETIME_IN_SECONDS)->shouldBeCalledOnce()->willReturn('OK');

        $this->assertSame([], $service->getAssignments(Uuid::fromString(self::USER_ID)));
    }

    public function testAssignmentsAreReadFromTheCacheIfPresent(): void
    {
        $service = $this->buildService();
        $this->redis->get(self::CACHE_KEY)->willReturn('[{"role":"admin","issuer":"cli","assigned":"2026-11-29T21:00:00+00:00"}]');
        $this->elementManager->getNode(Argument::any())->shouldNotBeCalled();

        $assignments = $service->getAssignments(Uuid::fromString(self::USER_ID));

        $this->assertCount(1, $assignments);
        $this->assertSame('admin', $assignments[0]->getRole());
        $this->assertSame('cli', $assignments[0]->getIssuer());
    }

    public function testCorruptedCacheEntriesAreIgnored(): void
    {
        $this->userNode = $this->buildUserNode(self::USER_ID, [['role' => 'admin', 'issuer' => 'cli', 'assigned' => '2026-11-29T21:00:00+00:00']]);
        $service = $this->buildService();
        foreach (['not json', '{"a":1}', '[1]', '[{"role":"admin"}]', '"string"'] as $corrupted) {
            $this->redis->get(self::CACHE_KEY)->willReturn($corrupted);
            $this->assertCount(1, $service->getAssignments(Uuid::fromString(self::USER_ID)), $corrupted);
        }
    }

    public function testAssignmentsAreReadFromTheNodeIncludingDocumentsOfTheDocumentDatabase(): void
    {
        $this->userNode = $this->buildUserNode(self::USER_ID, [
            new BSONDocument(['role' => 'admin', 'issuer' => 'cli', 'assigned' => '2026-11-29T21:00:00+00:00']),
            ['role' => 'manager', 'issuer' => 'api:user:'.self::OTHER_USER_ID, 'assigned' => '2026-11-29T21:05:00+00:00'],
        ]);
        $service = $this->buildService();

        $assignments = $service->getAssignments(Uuid::fromString(self::USER_ID));

        $this->assertCount(2, $assignments);
        $this->assertSame('admin', $assignments[0]->getRole());
        $this->assertSame('manager', $assignments[1]->getRole());
        $this->assertSame('api:user:'.self::OTHER_USER_ID, $assignments[1]->getIssuer());
    }

    public function testMalformedAssignmentsAreIgnoredWithAWarning(): void
    {
        $this->userNode = $this->buildUserNode(self::USER_ID, [
            'not an assignment',
            ['role' => 'admin'],
            ['role' => 'manager', 'issuer' => 'cli', 'assigned' => '2026-11-29T21:00:00+00:00'],
        ]);
        $service = $this->buildService(self::roles());

        $assignments = $service->getAssignments(Uuid::fromString(self::USER_ID));

        $this->assertCount(1, $assignments);
        $this->assertSame('manager', $assignments[0]->getRole());
        $warnings = array_filter($this->logs, static fn (array $log): bool => 'warning' === $log[0]);
        $this->assertCount(2, $warnings);
    }

    public function testPropertyWhichIsNotAListIsIgnored(): void
    {
        $this->userNode = $this->buildUserNode(self::USER_ID, 'admin');
        $service = $this->buildService(self::roles());

        $this->assertSame([], $service->getAssignments(Uuid::fromString(self::USER_ID)));
        $this->assertCount(1, $this->logs);
    }

    public function testAssignmentsOfUnknownRolesAreReportedAsWarnings(): void
    {
        $this->userNode = $this->buildUserNode(self::USER_ID, [['role' => 'ghost', 'issuer' => 'cli', 'assigned' => '2026-11-29T21:00:00+00:00']]);
        $service = $this->buildService(self::roles());

        $this->assertCount(1, $service->getAssignments(Uuid::fromString(self::USER_ID)));
        $this->assertCount(1, $this->logs);
        $this->assertSame('warning', $this->logs[0][0]);
        $this->assertSame('ghost', $this->logs[0][2]['role']);
    }

    public function testUnknownUserHasNoAssignments(): void
    {
        $service = $this->buildService();
        $this->assertSame([], $service->getAssignments(Uuid::fromString(self::OTHER_USER_ID)));
    }

    public function testUserCapabilitiesAreTheUnionOfTheCapabilitiesOfAllRoles(): void
    {
        $this->userNode = $this->buildUserNode(self::USER_ID, [
            ['role' => 'manager', 'issuer' => 'cli', 'assigned' => '2026-11-29T21:00:00+00:00'],
            ['role' => 'indexer', 'issuer' => 'cli', 'assigned' => '2026-11-29T21:00:00+00:00'],
            ['role' => 'ghost', 'issuer' => 'cli', 'assigned' => '2026-11-29T21:00:00+00:00'],
        ]);
        $service = $this->buildService(self::roles());

        $capabilities = $service->getUserCapabilities(Uuid::fromString(self::USER_ID));

        $this->assertEqualsCanonicalizing(['role.assign', 'index.manage'], $capabilities->toList());
    }

    public function testRoleWithWildcardGrantsTheWildcard(): void
    {
        $this->userNode = $this->buildUserNode(self::USER_ID, [['role' => 'admin', 'issuer' => 'cli', 'assigned' => '2026-11-29T21:00:00+00:00']]);
        $service = $this->buildService();

        $this->assertTrue($service->getUserCapabilities(Uuid::fromString(self::USER_ID))->hasWildcard());
    }

    public function testRolesGrantNothingIfTheConfigurationReplacesTheDefaultRoles(): void
    {
        $this->userNode = $this->buildUserNode(self::USER_ID, [['role' => 'admin', 'issuer' => 'cli', 'assigned' => '2026-11-29T21:00:00+00:00']]);
        $service = $this->buildService(['indexer' => ['capabilities' => ['index.manage']]]);

        $this->assertTrue($service->getUserCapabilities(Uuid::fromString(self::USER_ID))->isEmpty());
    }

    public function testAnonymousUserNeverHasCapabilitiesEvenIfItsNodeWasManipulated(): void
    {
        $service = $this->buildService();
        $this->elementManager->getNode(Argument::any())->shouldNotBeCalled();

        $this->assertTrue($service->getUserCapabilities(Uuid::fromString(self::ANONYMOUS_ID))->isEmpty());
    }

    public function testAssignRoleStoresTheAssignmentInvalidatesTheCacheAndLogsIt(): void
    {
        $service = $this->buildService(self::roles());

        $assignment = $service->assignRole(Uuid::fromString(self::USER_ID), 'manager', 'cli');

        $this->assertSame('manager', $assignment->getRole());
        $this->assertSame('cli', $assignment->getIssuer());
        $stored = $this->storedRoles();
        $this->assertCount(1, $stored);
        $this->assertSame('manager', $stored[0]['role']);
        $this->elementManager->merge($this->userNode)->shouldHaveBeenCalledOnce();
        $this->elementManager->flush()->shouldHaveBeenCalledOnce();
        $this->redis->del([self::CACHE_KEY])->shouldHaveBeenCalled();
        $this->lockService->release(Uuid::fromString(self::USER_ID), 'lock-token')->shouldHaveBeenCalledOnce();
        $infos = array_values(array_filter($this->logs, static fn (array $log): bool => 'info' === $log[0]));
        $this->assertCount(1, $infos);
        $this->assertSame('manager', $infos[0][2]['role']);
        $this->assertSame('cli', $infos[0][2]['issuer']);
        $this->assertSame(self::USER_ID, $infos[0][2]['userId']);
    }

    public function testAssigningTheSameRoleByTheSameIssuerReplacesTheAssignment(): void
    {
        $this->userNode = $this->buildUserNode(self::USER_ID, [['role' => 'manager', 'issuer' => 'cli', 'assigned' => '2020-01-01T00:00:00+00:00']]);
        $service = $this->buildService(self::roles());

        $service->assignRole(Uuid::fromString(self::USER_ID), 'manager', 'cli');

        $stored = $this->storedRoles();
        $this->assertCount(1, $stored);
        $this->assertNotSame('2020-01-01T00:00:00+00:00', $stored[0]['assigned']);
    }

    public function testAssigningTheSameRoleByAnotherIssuerKeepsBothAssignments(): void
    {
        $this->userNode = $this->buildUserNode(self::USER_ID, [['role' => 'manager', 'issuer' => 'cli', 'assigned' => '2020-01-01T00:00:00+00:00']]);
        $service = $this->buildService(self::roles());

        $service->assignRole(Uuid::fromString(self::USER_ID), 'manager', 'api:user:'.self::OTHER_USER_ID);

        $stored = $this->storedRoles();
        $this->assertCount(2, $stored);
        $this->assertSame(['cli', 'api:user:'.self::OTHER_USER_ID], array_column($stored, 'issuer'));
    }

    public function testAssigningRolesKeepsTheAssignmentsOfOtherRoles(): void
    {
        $this->userNode = $this->buildUserNode(self::USER_ID, [['role' => 'indexer', 'issuer' => 'cli', 'assigned' => '2020-01-01T00:00:00+00:00']]);
        $service = $this->buildService(self::roles());

        $service->assignRole(Uuid::fromString(self::USER_ID), 'manager', 'cli');

        $this->assertSame(['indexer', 'manager'], array_column($this->storedRoles(), 'role'));
    }

    public function testAssigningUndefinedRolesIsRejected(): void
    {
        $service = $this->buildService(self::roles());
        $this->elementManager->merge(Argument::any())->shouldNotBeCalled();

        try {
            $service->assignRole(Uuid::fromString(self::USER_ID), 'ghost', 'cli');
            $this->fail('Expected exception.');
        } catch (Client400BadContentException $exception) {
            $this->assertSame("Role 'ghost' is not defined in the instance configuration.", $exception->getDetail());
        }
    }

    public function testAnonymousUserCanNotBeAssignedRoles(): void
    {
        $service = $this->buildService(self::roles());
        $this->elementManager->merge(Argument::any())->shouldNotBeCalled();

        try {
            $service->assignRole(Uuid::fromString(self::ANONYMOUS_ID), 'manager', 'cli');
            $this->fail('Expected exception.');
        } catch (Client400BadContentException $exception) {
            $this->assertSame('The anonymous user can not be assigned roles.', $exception->getDetail());
        }
    }

    public function testRolesCanNotBeAssignedToUnknownElements(): void
    {
        $service = $this->buildService(self::roles());
        $this->expectException(Client404NotFoundException::class);
        $service->assignRole(Uuid::fromString(self::OTHER_USER_ID), 'manager', 'cli');
    }

    public function testRolesCanNotBeAssignedToElementsWhichAreNoUsers(): void
    {
        $this->userNode?->setLabel('Data');
        $service = $this->buildService(self::roles());
        $this->expectException(Client404NotFoundException::class);
        $service->assignRole(Uuid::fromString(self::USER_ID), 'manager', 'cli');
    }

    public function testAssigningWhileTheUserIsLockedFailsWithConflict(): void
    {
        $service = $this->buildService(self::roles(), locked: true);
        $this->elementManager->merge(Argument::any())->shouldNotBeCalled();
        $this->expectException(Client409ConflictException::class);
        $service->assignRole(Uuid::fromString(self::USER_ID), 'manager', 'cli');
    }

    public function testTheLockIsReleasedAndTheCacheIsInvalidatedIfWritingFails(): void
    {
        $service = $this->buildService(self::roles());
        $this->elementManager->flush()->willThrow(new RuntimeException('database is down'));

        try {
            $service->assignRole(Uuid::fromString(self::USER_ID), 'manager', 'cli');
            $this->fail('Expected exception.');
        } catch (RuntimeException) {
            $this->lockService->release(Uuid::fromString(self::USER_ID), 'lock-token')->shouldHaveBeenCalledOnce();
            $this->redis->del([self::CACHE_KEY])->shouldHaveBeenCalled();
        }
    }

    public function testRemoveRoleRemovesAllAssignmentsOfTheRoleWhoeverIssuedThem(): void
    {
        $this->userNode = $this->buildUserNode(self::USER_ID, [
            ['role' => 'manager', 'issuer' => 'cli', 'assigned' => '2020-01-01T00:00:00+00:00'],
            ['role' => 'indexer', 'issuer' => 'cli', 'assigned' => '2020-01-01T00:00:00+00:00'],
            ['role' => 'manager', 'issuer' => 'api:user:'.self::OTHER_USER_ID, 'assigned' => '2020-01-01T00:00:00+00:00'],
        ]);
        $service = $this->buildService(self::roles());

        $removed = $service->removeRole(Uuid::fromString(self::USER_ID), 'manager', 'cli');

        $this->assertSame(2, $removed);
        $this->assertSame(['indexer'], array_column($this->storedRoles(), 'role'));
        $this->redis->del([self::CACHE_KEY])->shouldHaveBeenCalled();
        $infos = array_values(array_filter($this->logs, static fn (array $log): bool => 'info' === $log[0]));
        $this->assertCount(1, $infos);
        $this->assertSame(2, $infos[0][2]['removedAssignments']);
    }

    public function testRemovingARoleWhichIsNotAssignedFailsWithNotFound(): void
    {
        $this->userNode = $this->buildUserNode(self::USER_ID, [['role' => 'indexer', 'issuer' => 'cli', 'assigned' => '2020-01-01T00:00:00+00:00']]);
        $service = $this->buildService(self::roles());

        try {
            $service->removeRole(Uuid::fromString(self::USER_ID), 'manager', 'cli');
            $this->fail('Expected exception.');
        } catch (Client404NotFoundException) {
            $this->assertSame(['indexer'], array_column($this->storedRoles(), 'role'));
            $this->assertSame([], array_filter($this->logs, static fn (array $log): bool => 'info' === $log[0]));
        }
    }

    public function testRolesWhichNoLongerExistCanStillBeRemoved(): void
    {
        $this->userNode = $this->buildUserNode(self::USER_ID, [['role' => 'ghost', 'issuer' => 'cli', 'assigned' => '2020-01-01T00:00:00+00:00']]);
        $service = $this->buildService(self::roles());

        $this->assertSame(1, $service->removeRole(Uuid::fromString(self::USER_ID), 'ghost', 'cli'));
        $this->assertSame([], $this->storedRoles());
    }

    public function testRemovingRolesFromUnknownUsersFailsWithNotFound(): void
    {
        $service = $this->buildService(self::roles());
        $this->expectException(Client404NotFoundException::class);
        $service->removeRole(Uuid::fromString(self::OTHER_USER_ID), 'manager', 'cli');
    }

    public function testCreateInitialAssignments(): void
    {
        $service = $this->buildService(self::roles());

        $assignments = $service->createInitialAssignments(['admin', 'manager', 'admin'], 'cli');

        $this->assertCount(2, $assignments);
        $this->assertSame(['admin', 'manager'], array_column($assignments, 'role'));
        $this->assertSame(['cli', 'cli'], array_column($assignments, 'issuer'));
        $this->assertSame([], $service->createInitialAssignments([], 'cli'));
    }

    public function testCreateInitialAssignmentsRejectsUndefinedRoles(): void
    {
        $service = $this->buildService(self::roles());
        $this->expectException(Client400BadContentException::class);
        $service->createInitialAssignments(['admin', 'ghost'], 'cli');
    }

    public function testGetUserNodeOrFail(): void
    {
        $service = $this->buildService();
        $this->assertSame($this->userNode, $service->getUserNodeOrFail(Uuid::fromString(self::USER_ID)));
        $this->expectException(Client404NotFoundException::class);
        $service->getUserNodeOrFail(Uuid::fromString(self::OTHER_USER_ID));
    }

    public function testActorMayManageRolesWhoseCapabilitiesItHolds(): void
    {
        $service = $this->buildService(self::roles());
        $service->assertActorHoldsCapabilitiesOfRole(new CapabilitySet(['role.assign']), 'manager');
        $service->assertActorHoldsCapabilitiesOfRole(new CapabilitySet(['role.assign', 'index.manage']), 'indexer');
        $service->assertActorHoldsCapabilitiesOfRole(new CapabilitySet(['*']), 'admin');
        $service->assertActorHoldsCapabilitiesOfRole(new CapabilitySet(['*']), 'indexer');
        $this->addToAssertionCount(1);
    }

    public function testActorMayNotManageRolesWithCapabilitiesItDoesNotHold(): void
    {
        $service = $this->buildService(self::roles());
        $this->expectException(Client403ForbiddenException::class);
        $service->assertActorHoldsCapabilitiesOfRole(new CapabilitySet(['role.assign']), 'indexer');
    }

    public function testActorWithoutWildcardMayNotManageRolesWithWildcard(): void
    {
        $service = $this->buildService(self::roles());
        try {
            $service->assertActorHoldsCapabilitiesOfRole(new CapabilitySet(['role.assign', 'index.manage', 'user.manage', 'group.manage']), 'admin');
            $this->fail('Expected exception.');
        } catch (Client403ForbiddenException $exception) {
            $this->assertStringContainsString('*', $exception->getDetail());
        }
    }

    public function testRolesWhichNoLongerExistCanBeManagedByEveryone(): void
    {
        $service = $this->buildService(self::roles());
        $service->assertActorHoldsCapabilitiesOfRole(CapabilitySet::empty(), 'ghost');
        $this->addToAssertionCount(1);
    }
}
