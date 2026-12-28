<?php

declare(strict_types=1);

namespace App\Service\Worker;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\Exception\InvalidUuidException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Helper\Regex;
use App\Service\CapabilityService;
use App\Service\ElementManager;
use App\Service\ElementToRawService;
use App\Service\Schema\BuiltInSchemaProvider;
use App\Service\Schema\EmbeddedExpressionService;
use App\Service\UserRoleService;
use App\Type\NodeElement;
use App\Type\RedisPrefixType;
use App\Type\RelationElement;
use App\Type\Uuid;
use App\Type\Worker\WorkerDefinition;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Laudis\Neo4j\Databags\Statement;
use Predis\Client as RedisClient;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;

use function Safe\preg_match;
use function Safe\preg_replace;

/**
 * Stores and validates worker definitions. Workers are nodes of the type `Worker`, the user a worker runs as is the end
 * node of its `RUNS_AS` relation. Both are managed types, they are only written here, never with the generic element
 * endpoints, see {@see BuiltInSchemaProvider::MANAGED_TYPES}.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 */
class WorkerService
{
    public const string LABEL = 'Worker';
    public const string RUNS_AS = BuiltInSchemaProvider::RUNS_AS_TYPE;
    public const string NAME_REGEX = '[A-Za-z0-9][A-Za-z0-9._-]{0,35}';
    public const string NAME_PATTERN = '/^'.self::NAME_REGEX.'$/D';
    /** the route requirement of `idOrName`: an id in any of its formats, or a name */
    public const string ID_OR_NAME_ROUTE = Regex::UUID_CONTROLLER.'|'.self::NAME_REGEX;
    public const int LOCK_TTL_IN_MILLISECONDS = 15000;
    public const int LOCK_WAIT_IN_MICROSECONDS = 5_000_000;
    private const array SERVER_PROPERTIES = ['createdAt', 'createdBy', 'updatedAt', 'updatedBy'];
    private const array BODY_KEYS = ['name', 'description', 'enabled', 'priority', 'exclusiveKey', 'events', 'types', 'rule', 'renditions', 'user'];

    public function __construct(
        private CypherEntityManager $cypherEntityManager,
        private ElementManager $elementManager,
        private ElementToRawService $elementToRawService,
        private EmbeddedExpressionService $embeddedExpressionService,
        private EmberNexusConfiguration $emberNexusConfiguration,
        private CapabilityService $capabilityService,
        private UserRoleService $userRoleService,
        private RedisClient $redisClient,
        private WorkerCleanupService $workerCleanupService,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
        private Client403ForbiddenExceptionFactory $client403ForbiddenExceptionFactory,
        private Client404NotFoundExceptionFactory $client404NotFoundExceptionFactory,
        private Client409ConflictExceptionFactory $client409ConflictExceptionFactory,
    ) {
    }

    public function assertMayDefine(): void
    {
        if (!$this->capabilityService->hasEffectiveCapability(EmberNexusConfiguration::CAPABILITY_WORKER_DEFINE)) {
            throw $this->client403ForbiddenExceptionFactory->createFromTemplate(sprintf("This action requires the capability '%s'.", EmberNexusConfiguration::CAPABILITY_WORKER_DEFINE));
        }
    }

    /**
     * @return array{definitions: list<WorkerDefinition>, total: int}
     */
    public function list(int $page, int $pageSize): array
    {
        $client = $this->cypherEntityManager->getClient();
        $total = $client->runStatement(Statement::create('MATCH (w:Worker) RETURN count(w) AS total'))->first()->get('total');
        $result = $client->runStatement(Statement::create(
            'MATCH (w:Worker) RETURN w.id AS id ORDER BY w.name ASC SKIP $skip LIMIT $limit',
            ['skip' => max(0, ($page - 1) * $pageSize), 'limit' => $pageSize]
        ));
        $ids = [];
        foreach ($result as $row) {
            $id = $row->get('id');
            if (is_string($id)) {
                $ids[] = Uuid::fromString($id);
            }
        }

        return ['definitions' => $this->loadDefinitions($ids), 'total' => is_int($total) ? $total : 0];
    }

    /**
     * All workers, e.g. to build the structures which match events.
     *
     * @return list<WorkerDefinition>
     */
    public function getAll(): array
    {
        $ids = [];
        foreach ($this->cypherEntityManager->getClient()->runStatement(Statement::create('MATCH (w:Worker) RETURN w.id AS id ORDER BY w.name ASC')) as $row) {
            $id = $row->get('id');
            if (is_string($id)) {
                $ids[] = Uuid::fromString($id);
            }
        }

        return $this->loadDefinitions($ids);
    }

    /**
     * @param string $idOrName the id of the worker in any format, or its name
     */
    public function find(string $idOrName): ?WorkerDefinition
    {
        $id = $this->resolveId($idOrName);
        if (null === $id) {
            return null;
        }

        return $this->loadDefinitions([$id])[0] ?? null;
    }

    public function getOrFail(string $idOrName): WorkerDefinition
    {
        return $this->find($idOrName) ?? throw $this->client404NotFoundExceptionFactory->createFromTemplate();
    }

    public static function looksLikeId(string $value): bool
    {
        return 1 === preg_match(Regex::UUID, $value);
    }

    /**
     * Creates or replaces a worker. Optional properties which are missing are reset to their defaults. `user` is
     * required: `null` removes the `RUNS_AS` relation, a different user replaces it, the same user keeps it.
     *
     * @param array<string, mixed> $body
     *
     * @return array{definition: WorkerDefinition, created: bool}
     */
    public function put(string $idOrName, array $body): array
    {
        $this->assertMayDefine();
        $body = self::withoutServerProperties($body);
        $this->assertKnownKeys($body);
        // leaving it out would silently disable the worker
        if (!array_key_exists('user', $body)) {
            throw $this->client400BadContentExceptionFactory->createFromDetail("The property 'user' is required, use null for a worker without user.");
        }
        $byId = self::looksLikeId($idOrName);
        if (!$byId) {
            if (!array_key_exists('name', $body)) {
                $body['name'] = $idOrName;
            } elseif ($body['name'] !== $idOrName) {
                throw $this->client400BadContentExceptionFactory->createFromDetail('The name in the body does not match the name in the path.');
            }
        }

        return $this->withLock(function () use ($idOrName, $byId, $body): array {
            $existing = $this->find($idOrName);
            $id = $existing->id ?? ($byId ? Uuid::fromString($idOrName) : Uuid::generate());
            if (null === $existing && $byId && $this->elementManager->elementExists($id)) {
                throw $this->client409ConflictExceptionFactory->createFromDetail('An element with this id exists already.');
            }
            $definition = $this->buildDefinition($id, $body, $existing);

            return $this->persist($definition, $existing, true, $this->parseUser($body));
        });
    }

    /**
     * @param array<string, mixed> $patch merge patch
     */
    public function patch(string $idOrName, array $patch): WorkerDefinition
    {
        $this->assertMayDefine();
        $patch = self::withoutServerProperties($patch);
        $this->assertKnownKeys($patch);
        if (array_key_exists('name', $patch) && !self::looksLikeId($idOrName) && $patch['name'] !== $idOrName) {
            // renaming is done with the id in the path
            throw $this->client400BadContentExceptionFactory->createFromDetail('The name in the body does not match the name in the path, use the id of the worker to rename it.');
        }

        return $this->withLock(function () use ($idOrName, $patch): WorkerDefinition {
            $existing = $this->getOrFail($idOrName);
            $merged = $patch + $existing->toDefinitionArray();
            if (array_key_exists('name', $patch) && null === $patch['name']) {
                throw $this->client400BadContentExceptionFactory->createFromTemplate('name', 'string', null);
            }
            $definition = $this->buildDefinition($existing->id, $merged, $existing);

            return $this->persist($definition, $existing, array_key_exists('user', $patch), $this->parseUser($patch))['definition'];
        });
    }

    public function delete(string $idOrName): void
    {
        $this->assertMayDefine();
        $workerId = $this->withLock(function () use ($idOrName): ?string {
            $existing = $this->getOrFail($idOrName);
            $worker = $this->elementManager->getNode($existing->id);
            if (null === $worker) {
                return null;
            }
            $relation = $this->findRunsAsRelation($existing->id);
            if (null !== $relation) {
                $this->elementManager->delete($relation);
            }
            $this->elementManager->delete($worker);
            $this->elementManager->flush();

            return $existing->id->toString();
        });
        // outside of the lock, this can take a while
        if (null !== $workerId) {
            $this->workerCleanupService->workerDeleted($workerId);
        }
    }

    /**
     * Like schemas, workers ignore the properties which only the API sets, so that `data` of a response can be edited
     * and sent back.
     *
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private static function withoutServerProperties(array $body): array
    {
        return array_diff_key($body, array_flip(self::SERVER_PROPERTIES));
    }

    /**
     * @param array<string, mixed> $body
     */
    private function assertKnownKeys(array $body): void
    {
        foreach (array_keys($body) as $key) {
            if (!in_array($key, self::BODY_KEYS, true)) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("Unknown property '%s'.", $key));
            }
        }
    }

    /**
     * @param array<string, mixed> $body
     */
    private function parseUser(array $body): ?Uuid
    {
        $user = $body['user'] ?? null;
        if (null === $user) {
            return null;
        }
        if (!is_string($user)) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate('user', 'id of a user or null', $user);
        }
        try {
            return Uuid::fromString($user);
        } catch (InvalidUuidException) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate('user', 'id of a user or null', $user);
        }
    }

    /**
     * @param array<string, mixed> $body
     *
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     * @SuppressWarnings("PHPMD.NPathComplexity")
     */
    private function buildDefinition(Uuid $id, array $body, ?WorkerDefinition $existing): WorkerDefinition
    {
        $name = $body['name'] ?? null;
        if (!is_string($name) || 1 !== preg_match(self::NAME_PATTERN, $name) || self::looksLikeId($name)) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate('name', 'string of 1 to 36 characters, starting with a letter or digit, followed by letters, digits, dots, underscores or dashes, which is no element id', $name);
        }
        $this->assertNameIsFree($name, $id);
        $description = $this->optionalString($body, 'description');
        $exclusiveKey = $this->optionalString($body, 'exclusiveKey');
        if (null !== $exclusiveKey && (strlen($exclusiveKey) > 128 || '' === $exclusiveKey)) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate('exclusiveKey', 'string of 1 to 128 characters or null', $exclusiveKey);
        }
        $enabled = $body['enabled'] ?? true;
        if (!is_bool($enabled)) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate('enabled', 'boolean', $enabled);
        }
        $priority = $body['priority'] ?? 0;
        if (!is_int($priority)) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate('priority', 'integer', $priority);
        }
        $renditions = $this->parseRenditions($body, $existing);
        $events = $this->parseStringList($body, 'events');
        foreach ($events as $event) {
            if (!in_array($event, WorkerDefinition::EVENTS, true)) {
                throw $this->client400BadContentExceptionFactory->createFromTemplate('events', 'list of create, update or delete', $events);
            }
        }
        $types = $this->parseStringList($body, 'types');
        foreach ($types as $type) {
            if (!WorkerTypePatternService::isValidPattern($type)) {
                throw $this->client400BadContentExceptionFactory->createFromTemplate('types', 'list of type names or patterns with *', $types);
            }
        }
        $rule = $this->optionalString($body, 'rule');
        if (null !== $rule) {
            $this->assertRuleCompiles($rule);
        }

        return new WorkerDefinition(
            $id,
            $name,
            $description,
            $enabled,
            $priority,
            $exclusiveKey,
            $events,
            $types,
            $rule,
            $existing?->userId,
            null !== $rule && self::ruleReferencesPrevious($rule),
            renditions: $renditions,
        );
    }

    /**
     * New names have to be defined, which catches typos. Names which the worker already has stay valid, so that it can
     * still be changed after a definition was removed from the configuration.
     *
     * @param array<string, mixed> $body
     *
     * @return list<string> without duplicates
     */
    private function parseRenditions(array $body, ?WorkerDefinition $existing): array
    {
        /** @psalm-suppress MixedAssignment */
        $value = $body['renditions'] ?? [];
        if ([] === $value) {
            return [];
        }
        $names = $this->parseStringList($body, 'renditions');
        foreach (array_diff($names, $existing->renditions ?? []) as $name) {
            if (null === $this->emberNexusConfiguration->getRenditions()->getDefinition($name)) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'renditions': there is no rendition definition with the name '%s'.", $name));
            }
        }

        return $names;
    }

    /**
     * Whether the rule uses the variable `previous`, which is only available while the write request runs. String
     * literals are ignored; a false positive only makes the worker match during the request.
     */
    public static function ruleReferencesPrevious(string $rule): bool
    {
        $withoutStrings = preg_replace('/"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'|`[^`]*`/s', '""', $rule);

        return 1 === preg_match('/(?<![\w.])previous(?!\w)/', $withoutStrings);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function optionalString(array $body, string $key): ?string
    {
        $value = $body[$key] ?? null;
        if (null !== $value && !is_string($value)) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate($key, 'string or null', $value);
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return list<string> non-empty, without duplicates
     */
    private function parseStringList(array $body, string $key): array
    {
        $value = $body[$key] ?? null;
        if (!is_array($value) || !array_is_list($value) || [] === $value) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate($key, 'non-empty list of strings', $value);
        }
        foreach ($value as $item) {
            if (!is_string($item) || '' === $item) {
                throw $this->client400BadContentExceptionFactory->createFromTemplate($key, 'non-empty list of strings', $value);
            }
        }

        /** @var non-empty-list<non-empty-string> $value */
        return array_values(array_unique($value));
    }

    private function assertRuleCompiles(string $rule): void
    {
        if (strlen($rule) > $this->emberNexusConfiguration->getExpressionMaxLength()) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf('The rule exceeds the maximum length of %d characters.', $this->emberNexusConfiguration->getExpressionMaxLength()));
        }
        $errors = $this->embeddedExpressionService->findWorkerRuleCompileErrors([$rule]);
        if ([] !== $errors) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf('The rule does not compile: %s', $errors[0]));
        }
    }

    private function assertNameIsFree(string $name, Uuid $ownId): void
    {
        $result = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            'MATCH (w:Worker {name: $name}) RETURN w.id AS id',
            ['name' => $name]
        ));
        foreach ($result as $row) {
            if ($row->get('id') !== $ownId->toString()) {
                throw $this->client409ConflictExceptionFactory->createFromDetail(sprintf("A worker with the name '%s' exists already.", $name));
            }
        }
    }

    private function assertUserCanBeWorkerUser(Uuid $userId): void
    {
        if ($this->userRoleService->isAnonymousUser($userId)) {
            throw $this->client400BadContentExceptionFactory->createFromDetail('Workers can not run as the anonymous user.');
        }
        $user = $this->elementManager->getElement($userId);
        if (!$user instanceof NodeElementInterface || 'User' !== $user->getLabel()) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate('user', 'id of an existing user', $userId->toString());
        }
    }

    /**
     * @return array{definition: WorkerDefinition, created: bool}
     */
    private function persist(WorkerDefinition $definition, ?WorkerDefinition $existing, bool $userGiven, ?Uuid $userId): array
    {
        if ($userGiven && null !== $userId) {
            $this->assertUserCanBeWorkerUser($userId);
        }
        $node = null === $existing ? new NodeElement() : $this->elementManager->getNode($definition->id);
        if (null === $node) {
            throw $this->client404NotFoundExceptionFactory->createFromTemplate();
        }
        if (null === $existing) {
            $node->setLabel(self::LABEL)->setId($definition->id);
        }
        $node->addProperty('name', $definition->name);
        $node->addProperty('description', $definition->description);
        $node->addProperty('enabled', $definition->enabled);
        $node->addProperty('priority', $definition->priority);
        $node->addProperty('exclusiveKey', $definition->exclusiveKey);
        $node->addProperty('events', $definition->events);
        $node->addProperty('types', $definition->types);
        $node->addProperty('rule', $definition->rule);
        $node->addProperty('rulePrevious', $definition->ruleUsesPrevious);
        $node->addProperty('renditions', $definition->renditions);
        if (null === $existing) {
            $this->workerCleanupService->workerCreated($definition->id->toString());
            $this->elementManager->create($node);
        } else {
            $this->elementManager->merge($node);
        }

        if ($userGiven && !(null !== $userId && true === $existing?->userId?->equals($userId))) {
            $relation = $this->findRunsAsRelation($definition->id);
            if (null !== $relation) {
                $this->elementManager->delete($relation);
            }
            if (null !== $userId) {
                $this->elementManager->create($this->buildRunsAs($definition->id, $userId));
            }
        }
        $this->elementManager->flush();

        return ['definition' => $this->getOrFail($definition->id->toString()), 'created' => null === $existing];
    }

    private function buildRunsAs(Uuid $workerId, Uuid $userId): RelationElement
    {
        return (new RelationElement())
            ->setId(Uuid::generate())
            ->setType(self::RUNS_AS)
            ->setStart($workerId)
            ->setEnd($userId);
    }

    private function findRunsAsRelation(Uuid $workerId): ?RelationElementInterface
    {
        $result = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            'MATCH (:Worker {id: $id})-[r:RUNS_AS]->() RETURN r.id AS id LIMIT 1',
            ['id' => $workerId->toString()]
        ));
        foreach ($result as $row) {
            $id = $row->get('id');
            if (is_string($id)) {
                return $this->elementManager->getRelation(Uuid::fromString($id));
            }
        }

        return null;
    }

    private function resolveId(string $idOrName): ?Uuid
    {
        if (self::looksLikeId($idOrName)) {
            try {
                return Uuid::fromString($idOrName);
            } catch (InvalidUuidException) {
                return null;
            }
        }
        $result = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            'MATCH (w:Worker {name: $name}) RETURN w.id AS id LIMIT 1',
            ['name' => $idOrName]
        ));
        foreach ($result as $row) {
            $id = $row->get('id');
            if (is_string($id)) {
                return Uuid::fromString($id);
            }
        }

        return null;
    }

    /**
     * @param list<Uuid> $ids
     *
     * @return list<WorkerDefinition> in the order of the ids, without the ones which are no workers
     */
    private function loadDefinitions(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }
        $users = [];
        $result = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            'UNWIND $ids AS id MATCH (w:Worker {id: id})-[:RUNS_AS]->(u:User) RETURN w.id AS worker, u.id AS user',
            ['ids' => array_map(static fn (Uuid $id): string => $id->toString(), $ids)]
        ));
        foreach ($result as $row) {
            $worker = $row->get('worker');
            $user = $row->get('user');
            if (is_string($worker) && is_string($user)) {
                $users[$worker] = Uuid::fromString($user);
            }
        }
        $definitions = [];
        foreach ($this->elementManager->getElements($ids) as $element) {
            $elementId = $element->getId();
            if (!$element instanceof NodeElementInterface || self::LABEL !== $element->getLabel() || null === $elementId) {
                continue;
            }
            $definitions[] = $this->hydrate($element, $users[$elementId->toString()] ?? null);
        }

        return $definitions;
    }

    private function hydrate(NodeElementInterface $node, ?Uuid $userId): WorkerDefinition
    {
        $properties = $node->getProperties();
        $string = static fn (string $key): ?string => isset($properties[$key]) && is_string($properties[$key]) ? $properties[$key] : null;
        $list = static fn (string $key): array => isset($properties[$key]) && is_array($properties[$key]) ? array_values(array_filter($properties[$key], is_string(...))) : [];
        /** @psalm-suppress MixedAssignment */
        $priority = $properties['priority'] ?? 0;

        /** @var array<string, mixed> $data */
        $data = $this->elementToRawService->elementToRaw($node)['data'];

        return new WorkerDefinition(
            $node->getId() ?? Uuid::generate(),
            (string) $string('name'),
            $string('description'),
            false !== ($properties['enabled'] ?? true),
            is_int($priority) ? $priority : 0,
            $string('exclusiveKey'),
            $list('events'),
            $list('types'),
            $string('rule'),
            $userId,
            true === ($properties['rulePrevious'] ?? false),
            array_intersect_key($data, array_flip(self::SERVER_PROPERTIES)),
            $list('renditions'),
        );
    }

    /**
     * Definitions are written one at a time, which keeps the check of the unique name free of races.
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    private function withLock(callable $callback): mixed
    {
        $key = RedisPrefixType::LOCK_WORKER_DEFINITION->value;
        $token = bin2hex(random_bytes(16));
        $waited = 0;
        while (null === $this->redisClient->set($key, $token, 'PX', self::LOCK_TTL_IN_MILLISECONDS, 'NX')) {
            if ($waited >= self::LOCK_WAIT_IN_MICROSECONDS) {
                throw $this->client409ConflictExceptionFactory->createFromDetail('Another worker definition is being written, try again.');
            }
            usleep(25000);
            $waited += 25000;
        }
        try {
            return $callback();
        } finally {
            if ($this->redisClient->get($key) === $token) {
                $this->redisClient->del([$key]);
            }
        }
    }
}
