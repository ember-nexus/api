<?php

declare(strict_types=1);

namespace App\Service;

use App\Contract\NodeElementInterface;
use App\Exception\Client400BadContentException;
use App\Exception\Client403ForbiddenException;
use App\Exception\Client404NotFoundException;
use App\Exception\Client409ConflictException;
use App\Exception\Server500LogicErrorException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Factory\Type\RedisKeyFactory;
use App\Type\CapabilitySet;
use App\Type\RoleAssignment;
use App\Type\Uuid;
use ArrayObject;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use JsonException;
use Predis\Client as RedisClient;
use Psr\Log\LoggerInterface;
use Safe\DateTimeImmutable;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

/**
 * Reads and writes the role assignments of users.
 *
 * Assignments are stored in the internal property `_roles` of the user node, see {@see RoleAssignment}. The
 * assignments are cached in Redis, next to the token cache; every change invalidates the cache of the user.
 *
 * The roles themselves, i.e. which capabilities they consist of, are part of the instance configuration.
 */
class UserRoleService
{
    public const string PROPERTY_NAME = '_roles';
    public const int CACHE_LIFETIME_IN_SECONDS = 1800;

    public function __construct(
        private ElementManager $elementManager,
        private ElementRequestLockService $elementRequestLockService,
        private EmberNexusConfiguration $emberNexusConfiguration,
        private RedisClient $redisClient,
        private RedisKeyFactory $redisKeyFactory,
        private ParameterBagInterface $bag,
        private LoggerInterface $logger,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
        private Client403ForbiddenExceptionFactory $client403ForbiddenExceptionFactory,
        private Client404NotFoundExceptionFactory $client404NotFoundExceptionFactory,
        private Client409ConflictExceptionFactory $client409ConflictExceptionFactory,
        private Server500LogicErrorExceptionFactory $server500LogicErrorExceptionFactory,
    ) {
    }

    /**
     * @throws Server500LogicErrorException
     */
    public function isAnonymousUser(Uuid $userId): bool
    {
        $anonymousUserId = $this->bag->get('anonymousUserUUID');
        if (!is_string($anonymousUserId)) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate('Environment variable "ANONYMOUS_USER_UUID" must be set to a valid UUID.');
        }

        return $userId->equals(Uuid::fromString($anonymousUserId));
    }

    /**
     * Current assignments of the user, including assignments of roles which do not exist (anymore).
     *
     * @return list<RoleAssignment>
     */
    public function getAssignments(Uuid $userId): array
    {
        $cached = $this->redisClient->get((string) $this->redisKeyFactory->getUserRolesRedisKey($userId));
        if (is_string($cached)) {
            $assignments = $this->parseAssignments($cached);
            if (null !== $assignments) {
                return $assignments;
            }
        }

        $node = $this->elementManager->getNode($userId);
        $assignments = null === $node || 'User' !== $node->getLabel() ? [] : $this->getAssignmentsFromNode($node);
        $this->warnAboutUnknownRoles($userId, $assignments);
        $this->redisClient->set(
            (string) $this->redisKeyFactory->getUserRolesRedisKey($userId),
            $this->encodeAssignments($assignments),
            'EX',
            self::CACHE_LIFETIME_IN_SECONDS
        );

        return $assignments;
    }

    /**
     * Capabilities which the roles of the user currently grant. The anonymous user never has capabilities, even if its
     * node was manipulated to contain role assignments.
     *
     * @throws Server500LogicErrorException
     */
    public function getUserCapabilities(Uuid $userId): CapabilitySet
    {
        if ($this->isAnonymousUser($userId)) {
            return CapabilitySet::empty();
        }
        $capabilities = CapabilitySet::empty();
        foreach ($this->getAssignments($userId) as $assignment) {
            $roleCapabilities = $this->emberNexusConfiguration->getRoleCapabilities($assignment->getRole());
            if (null === $roleCapabilities) {
                continue;
            }
            $capabilities = $capabilities->union(new CapabilitySet($roleCapabilities));
        }

        return $capabilities;
    }

    /**
     * Assigns the role. Existing assignments of the same role by the same issuer are replaced; assignments by other
     * issuers are not touched.
     *
     * @throws Client400BadContentException
     * @throws Client404NotFoundException
     * @throws Client409ConflictException
     */
    public function assignRole(Uuid $userId, string $role, string $issuer): RoleAssignment
    {
        $this->assertRoleCanBeAssignedToUser($userId, $role);
        $assignment = new RoleAssignment($role, $issuer, new DateTimeImmutable());

        $this->modifyAssignments($userId, static function (array $assignments) use ($assignment, $issuer, $role): array {
            $assignments = array_values(array_filter(
                $assignments,
                static fn (RoleAssignment $existing): bool => $existing->getRole() !== $role || $existing->getIssuer() !== $issuer
            ));
            $assignments[] = $assignment;

            return $assignments;
        });

        $this->logger->info('Role assigned.', [
            'userId' => $userId->toString(),
            'role' => $role,
            'issuer' => $issuer,
            'assigned' => $assignment->getAssigned()->format(DATE_ATOM),
        ]);

        return $assignment;
    }

    /**
     * Removes all assignments of the role, whoever issued them.
     *
     * @return int number of removed assignments
     *
     * @throws Client404NotFoundException if the user does not exist or does not have the role
     * @throws Client409ConflictException
     */
    public function removeRole(Uuid $userId, string $role, string $issuer): int
    {
        $removed = 0;
        $this->modifyAssignments($userId, static function (array $assignments) use ($role, &$removed): array {
            $kept = array_values(array_filter(
                $assignments,
                static fn (RoleAssignment $existing): bool => $existing->getRole() !== $role
            ));
            $removed = count($assignments) - count($kept);

            return $kept;
        });

        if (0 === $removed) {
            throw $this->client404NotFoundExceptionFactory->createFromTemplate();
        }

        $this->logger->info('Role removed.', [
            'userId' => $userId->toString(),
            'role' => $role,
            'issuer' => $issuer,
            'removedAssignments' => $removed,
            'removed' => (new DateTimeImmutable())->format(DATE_ATOM),
        ]);

        return $removed;
    }

    /**
     * Builds the assignments of a user which does not exist yet, e.g. for `user:create --role`.
     *
     * @param list<string> $roles
     *
     * @return list<array{role: string, issuer: string, assigned: string}> value for the property `_roles`
     *
     * @throws Client400BadContentException
     */
    public function createInitialAssignments(array $roles, string $issuer): array
    {
        $assigned = new DateTimeImmutable();
        $assignments = [];
        foreach (array_values(array_unique($roles)) as $role) {
            $this->assertRoleIsDefined($role);
            $assignments[] = (new RoleAssignment($role, $issuer, $assigned))->toArray();
        }

        return $assignments;
    }

    /**
     * Roles can only be assigned or removed by users which hold all capabilities of the role themselves, otherwise
     * users with `role.assign` could escalate their own privileges. The wildcard counts as all capabilities.
     *
     * @throws Client403ForbiddenException
     */
    public function assertActorHoldsCapabilitiesOfRole(CapabilitySet $actorCapabilities, string $role): void
    {
        $roleCapabilities = $this->emberNexusConfiguration->getRoleCapabilities($role) ?? [];
        if ($actorCapabilities->containsAll($roleCapabilities)) {
            return;
        }
        $missing = array_values(array_filter(
            $roleCapabilities,
            static fn (string $capability): bool => !$actorCapabilities->contains($capability)
        ));

        throw $this->client403ForbiddenExceptionFactory->createFromTemplate(sprintf("Role '%s' can not be managed, as it contains capabilities which you do not hold yourself: %s.", $role, implode(', ', $missing)));
    }

    /**
     * @throws Client400BadContentException
     */
    public function assertRoleIsDefined(string $role): void
    {
        if (!$this->emberNexusConfiguration->hasRole($role)) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("Role '%s' is not defined in the instance configuration.", $role));
        }
    }

    /**
     * @throws Client400BadContentException
     * @throws Client404NotFoundException
     */
    public function assertRoleCanBeAssignedToUser(Uuid $userId, string $role): void
    {
        $this->assertRoleIsDefined($role);
        $this->getUserNodeOrFail($userId);
        if ($this->isAnonymousUser($userId)) {
            throw $this->client400BadContentExceptionFactory->createFromDetail('The anonymous user can not be assigned roles.');
        }
    }

    /**
     * @throws Client404NotFoundException if the element does not exist or is not a user
     */
    public function getUserNodeOrFail(Uuid $userId): NodeElementInterface
    {
        $node = $this->elementManager->getNode($userId);
        if (null === $node || 'User' !== $node->getLabel()) {
            throw $this->client404NotFoundExceptionFactory->createFromTemplate();
        }

        return $node;
    }

    public function invalidateCache(Uuid $userId): void
    {
        $this->redisClient->del([(string) $this->redisKeyFactory->getUserRolesRedisKey($userId)]);
    }

    /**
     * @param callable(list<RoleAssignment>): list<RoleAssignment> $modification
     *
     * @throws Client404NotFoundException
     * @throws Client409ConflictException
     */
    private function modifyAssignments(Uuid $userId, callable $modification): void
    {
        $lockToken = $this->elementRequestLockService->acquire($userId);
        if (null === $lockToken) {
            throw $this->client409ConflictExceptionFactory->createFromDetail(sprintf("Another request is currently modifying the element with id '%s', please retry once it has finished.", $userId->toString()));
        }
        try {
            $node = $this->getUserNodeOrFail($userId);
            $assignments = $modification($this->getAssignmentsFromNode($node));
            $node->addProperty(self::PROPERTY_NAME, array_map(
                static fn (RoleAssignment $assignment): array => $assignment->toArray(),
                $assignments
            ));
            $this->elementManager->merge($node);
            $this->elementManager->flush();
        } finally {
            $this->invalidateCache($userId);
            $this->elementRequestLockService->release($userId, $lockToken);
        }
    }

    /**
     * @return list<RoleAssignment>
     */
    private function getAssignmentsFromNode(NodeElementInterface $node): array
    {
        if (!$node->hasProperty(self::PROPERTY_NAME)) {
            return [];
        }
        $raw = $node->getProperty(self::PROPERTY_NAME);
        if (!is_array($raw)) {
            $this->logger->warning('Property _roles of user is not a list, ignoring it.', ['userId' => $node->getId()?->toString()]);

            return [];
        }
        $assignments = [];
        /** @psalm-suppress MixedAssignment */
        foreach ($raw as $rawAssignment) {
            // the document database returns nested documents as objects
            if ($rawAssignment instanceof ArrayObject) {
                $rawAssignment = $rawAssignment->getArrayCopy();
            }
            $assignment = is_array($rawAssignment) ? RoleAssignment::tryFromArray($rawAssignment) : null;
            if (null === $assignment) {
                $this->logger->warning('Ignoring malformed role assignment of user.', ['userId' => $node->getId()?->toString()]);
                continue;
            }
            $assignments[] = $assignment;
        }

        return $assignments;
    }

    /**
     * @param list<RoleAssignment> $assignments
     */
    private function warnAboutUnknownRoles(Uuid $userId, array $assignments): void
    {
        foreach ($assignments as $assignment) {
            if (!$this->emberNexusConfiguration->hasRole($assignment->getRole())) {
                $this->logger->warning('User has a role assignment of a role which is not defined in the instance configuration; it grants nothing.', [
                    'userId' => $userId->toString(),
                    'role' => $assignment->getRole(),
                    'issuer' => $assignment->getIssuer(),
                ]);
            }
        }
    }

    /**
     * @param list<RoleAssignment> $assignments
     */
    private function encodeAssignments(array $assignments): string
    {
        return json_encode(
            array_map(static fn (RoleAssignment $assignment): array => $assignment->toArray(), $assignments),
            JSON_THROW_ON_ERROR
        );
    }

    /**
     * @return list<RoleAssignment>|null null if the cached value is corrupted
     */
    private function parseAssignments(string $encoded): ?array
    {
        try {
            $decoded = json_decode($encoded, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        if (!is_array($decoded)) {
            return null;
        }
        $assignments = [];
        /** @psalm-suppress MixedAssignment */
        foreach ($decoded as $raw) {
            $assignment = is_array($raw) ? RoleAssignment::tryFromArray($raw) : null;
            if (null === $assignment) {
                return null;
            }
            $assignments[] = $assignment;
        }

        return $assignments;
    }
}
