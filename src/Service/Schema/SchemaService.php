<?php

declare(strict_types=1);

namespace App\Service\Schema;

use App\Contract\NodeElementInterface;
use App\EventSystem\Schema\Event\SchemaAfterWriteEvent;
use App\EventSystem\Schema\Event\SchemaBeforeWriteEvent;
use App\Exception\Client400BadContentException;
use App\Exception\Client404NotFoundException;
use App\Exception\Client409ConflictException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Factory\Type\RedisKeyFactory;
use App\Helper\SchemaTypeNameHelper;
use App\Service\ElementManager;
use App\Service\GraphStructureService;
use App\Type\ElementKind;
use App\Type\NodeElement;
use App\Type\RelationElement;
use App\Type\Schema\SchemaDefinition;
use App\Type\Schema\SchemaMode;
use App\Type\Schema\SchemaRevisionAction;
use App\Type\Uuid;
use Laudis\Neo4j\Databags\Statement;
use Predis\Client as RedisClient;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Service\ResetInterface;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;
use Throwable;

/**
 * Stores and changes the schemas of node labels and relation types.
 *
 * Every type has exactly one `Schema` node, whose `name` is the type. The node is created
 *
 * - by a client with {@see save()},
 * - by the API the first time an element of the type is written, as an empty `auto` schema ({@see ensureSchemaForType()}),
 * - by `schema:sync` and the backup load, for the built-in types and all types which exist in the database.
 *
 * Creation and changes of a schema are serialized with a lock per type name, so concurrent first writes of a type
 * result in exactly one node. Every change of an existing schema is recorded as an immutable `SchemaRevision` node,
 * which is connected to the schema with `HAS_REVISION`.
 *
 * The stored definition is cached in Redis, as it is needed for every write of an element.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 * @SuppressWarnings("PHPMD.TooManyPublicMethods")
 *
 * @psalm-suppress RedundantCastGivenDocblockType
 */
class SchemaService implements ResetInterface
{
    public const int CACHE_TTL_IN_SECONDS = 3600;
    public const int LOCK_TTL_IN_MILLISECONDS = 15000;
    public const int LOCK_WAIT_IN_MILLISECONDS = 5000;
    private const int LOCK_RETRY_DELAY_IN_MICROSECONDS = 25000;

    private bool $implicitCreationEnabled = true;
    private bool $ensuring = false;

    /**
     * Names which are known to have a schema node, for the rest of the process.
     *
     * @var array<string, true>
     */
    private array $knownNames = [];

    public function __construct(
        private CypherEntityManager $cypherEntityManager,
        private ElementManager $elementManager,
        private RedisClient $redisClient,
        private RedisKeyFactory $redisKeyFactory,
        private BuiltInSchemaProvider $builtInSchemaProvider,
        private GraphStructureService $graphStructureService,
        private EventDispatcherInterface $eventDispatcher,
        private LoggerInterface $logger,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
        private Client404NotFoundExceptionFactory $client404NotFoundExceptionFactory,
        private Client409ConflictExceptionFactory $client409ConflictExceptionFactory,
        private int $lockWaitInMilliseconds = self::LOCK_WAIT_IN_MILLISECONDS,
    ) {
    }

    public function reset(): void
    {
        $this->knownNames = [];
        $this->ensuring = false;
    }

    /**
     * Backup loads write elements of all types before the schemas of the backup are applied, so the implicit creation
     * of schemas is switched off while a backup is loaded.
     */
    public function setImplicitCreationEnabled(bool $enabled): void
    {
        $this->implicitCreationEnabled = $enabled;
    }

    /**
     * The definition as stored, without the built-in properties of the code.
     */
    public function getStored(string $name): ?SchemaDefinition
    {
        $cached = $this->readCache($name);
        if (null !== $cached) {
            return $cached;
        }
        $stored = $this->loadFromDatabase($name);
        if (null !== $stored) {
            $this->writeCache($stored);
        }

        return $stored;
    }

    /**
     * The definition which is used to validate elements, see {@see BuiltInSchemaProvider::getEffectiveDefinition()}.
     */
    public function getEffective(string $name): ?SchemaDefinition
    {
        $stored = $this->getStored($name);

        return null === $stored ? null : $this->builtInSchemaProvider->getEffectiveDefinition($stored);
    }

    /**
     * Schemas of types which exist since before schemas did, or of built-in types which `schema:sync` did not write
     * yet, are created when they are read for the first time.
     *
     * @throws Client404NotFoundException if there is no such type
     */
    public function getStoredOrFail(string $name): SchemaDefinition
    {
        $stored = $this->getStored($name);
        if (null !== $stored) {
            return $stored;
        }
        $builtIn = $this->builtInSchemaProvider->get($name);
        $kind = $builtIn?->getKind();
        if (null === $kind) {
            foreach ([ElementKind::NODE, ElementKind::RELATION] as $candidate) {
                if ($this->isKnownType($candidate, $name)) {
                    $kind = $candidate;
                    break;
                }
            }
        }
        if (null !== $kind && $this->implicitCreationEnabled) {
            $this->createIfMissing($kind, $name);
            $stored = $this->getStored($name);
        }
        if (null === $stored) {
            throw $this->client404NotFoundExceptionFactory->createFromTemplate();
        }

        return $stored;
    }

    /**
     * @throws Client404NotFoundException
     */
    public function getIdOrFail(string $name): Uuid
    {
        $id = $this->getStoredOrFail($name)->getId();
        if (null === $id) {
            throw $this->client404NotFoundExceptionFactory->createFromTemplate();
        }

        return $id;
    }

    /**
     * Whether the type is part of the instance already, either because of its schema or because elements of it
     * exist. Types of the instance are not checked against the naming rules of new types.
     */
    public function isKnownType(ElementKind $kind, string $name): bool
    {
        if (null !== $this->getStored($name)) {
            return true;
        }
        $types = ElementKind::NODE === $kind ? $this->graphStructureService->getNodeTypes() : $this->graphStructureService->getRelationTypes();

        return in_array($name, $types, true);
    }

    /**
     * @return array{ids: list<Uuid>, total: int}
     */
    public function listIds(int $page, int $pageSize): array
    {
        $client = $this->cypherEntityManager->getClient();
        $total = $client->runStatement(Statement::create('MATCH (s:Schema) RETURN count(s) AS total'))->first()->get('total');
        $result = $client->runStatement(Statement::create(
            'MATCH (s:Schema) RETURN s.id AS id ORDER BY s.name ASC SKIP $skip LIMIT $limit',
            ['skip' => max(0, ($page - 1) * $pageSize), 'limit' => $pageSize]
        ));
        $ids = [];
        foreach ($result as $row) {
            $id = $row->get('id');
            if (is_string($id)) {
                $ids[] = Uuid::fromString($id);
            }
        }

        return ['ids' => $ids, 'total' => is_int($total) ? $total : 0];
    }

    /**
     * @return list<string> the names of all schemas
     */
    public function listNames(): array
    {
        $names = [];
        foreach ($this->cypherEntityManager->getClient()->runStatement(Statement::create('MATCH (s:Schema) RETURN s.name AS name ORDER BY name ASC')) as $row) {
            $name = $row->get('name');
            if (is_string($name)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * @return array{ids: list<Uuid>, total: int} the revisions of the schema, newest first
     */
    public function listRevisionIds(SchemaDefinition $schema, int $page, int $pageSize): array
    {
        $client = $this->cypherEntityManager->getClient();
        $parameters = ['id' => $schema->getId()?->toString()];
        $total = $client->runStatement(Statement::create(
            sprintf('MATCH (:Schema {id: $id})-[:%s]->(r:SchemaRevision) RETURN count(r) AS total', BuiltInSchemaProvider::HAS_REVISION_TYPE),
            $parameters
        ))->first()->get('total');
        $result = $client->runStatement(Statement::create(
            sprintf('MATCH (:Schema {id: $id})-[:%s]->(r:SchemaRevision) RETURN r.id AS id ORDER BY r.version DESC SKIP $skip LIMIT $limit', BuiltInSchemaProvider::HAS_REVISION_TYPE),
            [...$parameters, 'skip' => max(0, ($page - 1) * $pageSize), 'limit' => $pageSize]
        ));
        $ids = [];
        foreach ($result as $row) {
            $id = $row->get('id');
            if (is_string($id)) {
                $ids[] = Uuid::fromString($id);
            }
        }

        return ['ids' => $ids, 'total' => is_int($total) ? $total : 0];
    }

    /**
     * Replaces the definition of the schema of a type, creating the schema if it does not exist yet. Saving the
     * definition which is stored already does nothing, in particular it does not create a revision.
     *
     * @param array{mode: SchemaMode, properties: array<string, array<string, mixed>>, files: array<string, mixed>|null, rules?: list<array<string, string>>} $definition
     *
     * @throws Client400BadContentException
     * @throws Client409ConflictException
     */
    public function save(string $name, array $definition, SchemaRevisionAction $action = SchemaRevisionAction::UPDATE): SchemaDefinition
    {
        $kind = SchemaTypeNameHelper::getKindFromName($name);
        $stored = $this->getStored($name);
        if (null === $kind && null === $stored && !$this->isKnownType(ElementKind::NODE, $name) && !$this->isKnownType(ElementKind::RELATION, $name)) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("The type name '%s' is invalid, node labels are written in UpperCamelCase and relation types in SCREAMING_SNAKE_CASE.", $name));
        }
        $kind = $stored?->getKind() ?? $kind ?? (in_array($name, $this->graphStructureService->getRelationTypes(), true) ? ElementKind::RELATION : ElementKind::NODE);
        $this->builtInSchemaProvider->assertNoConflicts($name, $kind, $definition);

        return $this->withLock($name, function () use ($name, $kind, $definition, $action): SchemaDefinition {
            // read again, the first read was not protected by the lock
            $stored = $this->loadFromDatabase($name);
            if (null !== $stored && $stored->getKind() !== $kind) {
                throw $this->client409ConflictExceptionFactory->createFromDetail(sprintf("The type name '%s' is used by a schema of another kind.", $name));
            }
            $builtIn = $this->builtInSchemaProvider->get($name);
            $properties = $definition['properties'];
            if (null !== $builtIn && $builtIn->getKind() === $kind) {
                $properties = [...$properties, ...$builtIn->getProperties()];
            }
            $base = $stored ?? new SchemaDefinition($kind, $name, builtIn: null !== $builtIn && $builtIn->getKind() === $kind);
            $next = $base->withDefinition($definition['mode'], $properties, $definition['files'], $definition['rules'] ?? []);

            return $this->write($stored, $next, $action);
        });
    }

    /**
     * Removes everything which clients defined, the schema of the type falls back to `auto` (or to the built-in
     * definition), without touching existing elements.
     *
     * @throws Client404NotFoundException
     */
    public function resetToDefault(string $name): SchemaDefinition
    {
        $this->getStoredOrFail($name);

        return $this->withLock($name, function () use ($name): SchemaDefinition {
            $stored = $this->loadFromDatabase($name);
            if (null === $stored) {
                throw $this->client404NotFoundExceptionFactory->createFromTemplate();
            }
            $builtIn = $this->builtInSchemaProvider->get($name);
            $next = null !== $builtIn && $builtIn->getKind() === $stored->getKind()
                ? $stored->withDefinition($builtIn->getMode(), $builtIn->getProperties(), null)
                : $stored->withDefinition(SchemaMode::AUTO, [], null);

            return $this->write($stored, $next, SchemaRevisionAction::RESET);
        });
    }

    /**
     * Makes sure that the type has a schema node, used when elements of the type are written. Types which already
     * have a schema are answered from the cache.
     */
    public function ensureSchemaForType(ElementKind $kind, string $name): void
    {
        if (!$this->implicitCreationEnabled || $this->ensuring || array_key_exists($name, $this->knownNames)) {
            return;
        }
        if (null !== $this->getStored($name)) {
            $this->knownNames[$name] = true;

            return;
        }
        $this->ensuring = true;
        try {
            $this->createIfMissing($kind, $name);
            foreach ([BuiltInSchemaProvider::SCHEMA_LABEL, BuiltInSchemaProvider::SCHEMA_REVISION_LABEL] as $managedLabel) {
                if (!array_key_exists($managedLabel, $this->knownNames) && null === $this->getStored($managedLabel)) {
                    $this->createIfMissing(ElementKind::NODE, $managedLabel);
                }
            }
            if (null === $this->getStored(BuiltInSchemaProvider::HAS_REVISION_TYPE)) {
                $this->createIfMissing(ElementKind::RELATION, BuiltInSchemaProvider::HAS_REVISION_TYPE);
            }
        } finally {
            $this->ensuring = false;
        }
    }

    /**
     * Creates the schemas of all built-in types and of all types which exist in the database but have no schema yet,
     * and repairs the stored built-in schemas, i.e. the definitions of the code win over the stored ones.
     *
     * @return array{created: int, updated: int, unchanged: int}
     */
    public function sync(?callable $progress = null): array
    {
        $this->graphStructureService->refresh();
        $created = 0;
        $updated = 0;
        $unchanged = 0;

        foreach ($this->builtInSchemaProvider->getAll() as $name => $builtIn) {
            $stored = $this->loadFromDatabase($name);
            if (null === $stored) {
                $this->createIfMissing($builtIn->getKind(), $name);
                ++$created;
                continue;
            }
            $repaired = $this->builtInSchemaProvider->applyToStored($builtIn, $stored);
            if ($stored->getDefinitionAsArray() === $repaired->getDefinitionAsArray() && $stored->isBuiltIn()) {
                ++$unchanged;
                continue;
            }
            $this->withLock($name, fn (): SchemaDefinition => $this->write($stored, $repaired, SchemaRevisionAction::SYNC));
            ++$updated;
        }

        $implicitTypes = [];
        foreach ($this->graphStructureService->getNodeTypes() as $label) {
            $implicitTypes[$label] = ElementKind::NODE;
        }
        foreach ($this->graphStructureService->getRelationTypes() as $type) {
            $implicitTypes[$type] ??= ElementKind::RELATION;
        }
        foreach ($implicitTypes as $name => $kind) {
            if (null !== $this->builtInSchemaProvider->get((string) $name) || null !== $this->loadFromDatabase((string) $name)) {
                continue;
            }
            $this->createIfMissing($kind, (string) $name);
            ++$created;
            if (null !== $progress) {
                $progress((string) $name);
            }
        }

        return ['created' => $created, 'updated' => $updated, 'unchanged' => $unchanged];
    }

    /**
     * Drops the cached definition of the type, e.g. after a Schema node was written by something else than this
     * service, like the backup load.
     */
    public function forget(string $name): void
    {
        unset($this->knownNames[$name]);
        try {
            $this->redisClient->del([(string) $this->redisKeyFactory->getSchemaRedisKey($name)]);
        } catch (Throwable) {
            // without Redis nothing is cached across requests either
        }
    }

    private function createIfMissing(ElementKind $kind, string $name): void
    {
        $this->withLock($name, function () use ($kind, $name): void {
            $existing = $this->loadFromDatabase($name);
            if (null !== $existing) {
                $this->writeCache($existing);
                $this->knownNames[$name] = true;

                return;
            }
            $builtIn = $this->builtInSchemaProvider->get($name);
            $definition = null !== $builtIn && $builtIn->getKind() === $kind ? $builtIn : new SchemaDefinition($kind, $name);
            $definition = $definition->withId(Uuid::generate())->withVersion(1);
            $this->elementManager->create($definition->toNodeElement());
            $this->elementManager->flush();
            $this->writeCache($definition);
            $this->knownNames[$name] = true;
        });
    }

    /**
     * Writes the changed schema and its revision. Nothing is written if the definition did not change.
     */
    private function write(?SchemaDefinition $before, SchemaDefinition $after, SchemaRevisionAction $action): SchemaDefinition
    {
        if (null !== $before && $before->getDefinitionAsArray() === $after->getDefinitionAsArray() && $before->isBuiltIn() === $after->isBuiltIn()) {
            return $before;
        }
        $this->eventDispatcher->dispatch(new SchemaBeforeWriteEvent($before, $after, $action));

        $changes = $this->getChanges($before, $after);
        $builtIn = $this->builtInSchemaProvider->get($after->getName());
        $isBuiltIn = null !== $builtIn && $builtIn->getKind() === $after->getKind();
        $next = null === $before
            ? $after->withId(Uuid::generate())->withVersion(1)
            : $after->withVersion($before->getVersion() + 1);
        if (null === $before) {
            $this->elementManager->create($this->buildNode($next, $isBuiltIn));
        } else {
            // the stored node is changed, a merge of a node without its other properties would reset e.g. `created`
            $stored = $this->elementManager->getElement($before->getId() ?? Uuid::generate());
            if (!($stored instanceof NodeElementInterface)) {
                throw $this->client404NotFoundExceptionFactory->createFromTemplate();
            }
            $stored->addProperties($this->buildNode($next, $isBuiltIn)->getProperties());
            $this->elementManager->merge($stored);
        }
        $revision = (new NodeElement())
            ->setLabel(BuiltInSchemaProvider::SCHEMA_REVISION_LABEL)
            ->setId(Uuid::generate());
        $revision->addProperties([
            'schemaName' => $next->getName(),
            'kind' => $next->getKind()->value,
            'version' => $next->getVersion(),
            'action' => $action->value,
            'changes' => $changes,
            '_before' => $before?->getDefinitionAsArray(),
            '_after' => $next->getDefinitionAsArray(),
        ]);
        $this->elementManager->create($revision);
        $this->elementManager->create(
            (new RelationElement())
                ->setId(Uuid::generate())
                ->setType(BuiltInSchemaProvider::HAS_REVISION_TYPE)
                ->setStart($next->getId())
                ->setEnd($revision->getId())
        );
        $this->elementManager->flush();
        $this->forget($next->getName());
        $this->writeCache($next);
        $this->knownNames[$next->getName()] = true;
        $this->logger->info('Schema changed.', [
            'schema' => $next->getName(),
            'kind' => $next->getKind()->value,
            'version' => $next->getVersion(),
            'action' => $action->value,
            'changes' => $changes,
        ]);
        $this->eventDispatcher->dispatch(new SchemaAfterWriteEvent($before, $next, $action, $changes));

        return $next;
    }

    private function buildNode(SchemaDefinition $definition, bool $isBuiltIn): NodeElementInterface
    {
        $node = $definition->toNodeElement();
        $node->addProperty('builtIn', $isBuiltIn);

        return $node;
    }

    /**
     * @return list<string>
     */
    private function getChanges(?SchemaDefinition $before, SchemaDefinition $after): array
    {
        if (null === $before) {
            return ['mode', 'files', 'rules', ...array_map(static fn (string $name): string => 'properties.'.$name, array_keys($after->getProperties()))];
        }
        $changes = [];
        if ($before->getMode() !== $after->getMode()) {
            $changes[] = 'mode';
        }
        if ($before->getFiles() !== $after->getFiles()) {
            $changes[] = 'files';
        }
        if ($before->getRules() !== $after->getRules()) {
            $changes[] = 'rules';
        }
        $names = array_unique([...array_keys($before->getProperties()), ...array_keys($after->getProperties())]);
        sort($names);
        foreach ($names as $propertyName) {
            if (($before->getProperties()[$propertyName] ?? null) !== ($after->getProperties()[$propertyName] ?? null)) {
                $changes[] = 'properties.'.$propertyName;
            }
        }

        return $changes;
    }

    /**
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     *
     * @throws Client409ConflictException if the lock of the type name is held by another request for too long
     */
    private function withLock(string $name, callable $callback): mixed
    {
        $key = (string) $this->redisKeyFactory->getSchemaLockRedisKey($name);
        $token = bin2hex(random_bytes(16));
        $waitedInMicroseconds = 0;
        while (null === $this->redisClient->set($key, $token, 'PX', self::LOCK_TTL_IN_MILLISECONDS, 'NX')) {
            if ($waitedInMicroseconds >= $this->lockWaitInMilliseconds * 1000) {
                throw $this->client409ConflictExceptionFactory->createFromDetail(sprintf("The schema of '%s' is currently changed by another request, try again.", $name));
            }
            usleep(self::LOCK_RETRY_DELAY_IN_MICROSECONDS);
            $waitedInMicroseconds += self::LOCK_RETRY_DELAY_IN_MICROSECONDS;
        }
        try {
            return $callback();
        } finally {
            if ($this->redisClient->get($key) === $token) {
                $this->redisClient->del([$key]);
            }
        }
    }

    private function loadFromDatabase(string $name): ?SchemaDefinition
    {
        $result = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            'MATCH (s:Schema {name: $name}) RETURN s.id AS id LIMIT 1',
            ['name' => $name]
        ));
        if (0 === $result->count()) {
            return null;
        }
        $id = $result->first()->get('id');
        if (!is_string($id)) {
            return null;
        }
        $node = $this->elementManager->getElement(Uuid::fromString($id));
        if (!($node instanceof NodeElementInterface)) {
            return null;
        }

        return SchemaDefinition::fromNodeElement($node);
    }

    private function readCache(string $name): ?SchemaDefinition
    {
        try {
            $raw = $this->redisClient->get((string) $this->redisKeyFactory->getSchemaRedisKey($name));
            if (!is_string($raw)) {
                return null;
            }
            /** @var array<string, mixed> $data */
            $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);

            return SchemaDefinition::fromCacheArray($data);
        } catch (Throwable) {
            return null;
        }
    }

    private function writeCache(SchemaDefinition $definition): void
    {
        try {
            $this->redisClient->setex(
                (string) $this->redisKeyFactory->getSchemaRedisKey($definition->getName()),
                self::CACHE_TTL_IN_SECONDS,
                json_encode($definition->toCacheArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            );
        } catch (Throwable $throwable) {
            $this->logger->warning('Unable to cache the schema in Redis.', ['schema' => $definition->getName(), 'exception' => $throwable]);
        }
    }
}
