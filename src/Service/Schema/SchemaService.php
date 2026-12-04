<?php

declare(strict_types=1);

namespace App\Service\Schema;

use App\Contract\NodeElementInterface;
use App\Contract\SchemaBackendInterface;
use App\Exception\Client400BadContentException;
use App\Exception\Client404NotFoundException;
use App\Exception\Client409ConflictException;
use App\Exception\Client423LockedException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Factory\Exception\Client423LockedExceptionFactory;
use App\Helper\SchemaTypeNameHelper;
use App\Service\ElementManager;
use App\Service\GraphStructureService;
use App\Type\ElementKind;
use App\Type\NodeElement;
use App\Type\RelationElement;
use App\Type\Schema\SchemaDefinition;
use App\Type\Schema\SchemaMode;
use App\Type\Schema\SchemaRevisionAction;
use App\Type\Schema\StorageBackend;
use App\Type\Schema\StorageLayout;
use App\Type\Uuid;
use Closure;
use Laudis\Neo4j\Databags\Statement;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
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
 * The stored definitions are needed for every write of an element. They are read from the compiled cache of
 * {@see SchemaCacheService} and remembered for the rest of the request, with the database as the fallback.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 * @SuppressWarnings("PHPMD.TooManyPublicMethods")
 *
 * @psalm-suppress RedundantCastGivenDocblockType
 *
 * @psalm-type SchemaDefinitionArray = array{mode: SchemaMode, properties: array<string, array<string, mixed>>, files: array<string, mixed>|null, rules?: list<array<string, string>>, placement?: array<string, mixed>|null, indices?: array<string, mixed>|null}
 */
class SchemaService implements ResetInterface
{
    private bool $implicitCreationEnabled = true;
    private bool $ensuring = false;

    /**
     * Names which are known to have a schema node, for the rest of the process.
     *
     * @var array<string, true>
     */
    private array $knownNames = [];

    /**
     * Stored and effective definitions which were read in this request, null for types without schema.
     *
     * @var array<string, SchemaDefinition|null>
     */
    private array $storedMemo = [];
    /** @var array<string, SchemaDefinition|null> */
    private array $effectiveMemo = [];
    /** @var array<string, string> type name => token of the schema locks which this instance holds */
    private array $lockTokens = [];
    /** @var array<string, string> type name => token of the type write locks which this instance holds */
    private array $typeWriteLockTokens = [];

    public function __construct(
        private CypherEntityManager $cypherEntityManager,
        private ElementManager $elementManager,
        private SchemaLockService $schemaLockService,
        private SchemaCacheService $schemaCacheService,
        #[Autowire(lazy: true)]
        private SchemaImmediateApplyService $schemaImmediateApplyService,
        private BuiltInSchemaProvider $builtInSchemaProvider,
        private GraphStructureService $graphStructureService,
        private LoggerInterface $logger,
        private TypeWriteLockService $typeWriteLockService,
        /** @var iterable<SchemaBackendInterface> */
        #[AutowireIterator(SchemaBackendInterface::TAG)]
        private iterable $schemaBackends,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
        private Client404NotFoundExceptionFactory $client404NotFoundExceptionFactory,
        private Client409ConflictExceptionFactory $client409ConflictExceptionFactory,
        private Client423LockedExceptionFactory $client423LockedExceptionFactory,
    ) {
    }

    public function reset(): void
    {
        $this->knownNames = [];
        $this->ensuring = false;
        $this->clearMemo();
        $this->schemaCacheService->reset();
    }

    private function clearMemo(): void
    {
        $this->storedMemo = [];
        $this->effectiveMemo = [];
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
        if (!array_key_exists($name, $this->storedMemo)) {
            $this->storedMemo[$name] = $this->readStored($name);
        }

        return $this->storedMemo[$name];
    }

    /**
     * Reads the stored schema from the database, past every cache: for long running processes which must see changes
     * of other processes, e.g. a migration which checks between its steps that its schema was not changed.
     */
    public function getStoredWithoutCache(string $name): ?SchemaDefinition
    {
        return $this->loadFromDatabase($name);
    }

    private function readStored(string $name): ?SchemaDefinition
    {
        $schemas = $this->schemaCacheService->getSchemas(fn (): array => $this->loadAllAsCacheArrays());
        if (null === $schemas) {
            return $this->loadFromDatabase($name);
        }
        if (!array_key_exists($name, $schemas)) {
            // the cache holds all stored schemas, the type has none
            return null;
        }
        try {
            return SchemaDefinition::fromCacheArray($schemas[$name]);
        } catch (Throwable $throwable) {
            $this->logger->warning('The compiled schema cache holds an invalid schema.', ['schema' => $name, 'exception' => $throwable]);

            return $this->loadFromDatabase($name);
        }
    }

    /**
     * @return array<string, array<string, mixed>> the cache arrays of all stored schemas by name
     */
    private function loadAllAsCacheArrays(): array
    {
        $ids = [];
        foreach ($this->cypherEntityManager->getClient()->runStatement(Statement::create('MATCH (s:Schema) RETURN s.id AS id ORDER BY s.name ASC')) as $row) {
            $id = $row->get('id');
            if (is_string($id)) {
                $ids[] = Uuid::fromString($id);
            }
        }
        $schemas = [];
        foreach ($this->elementManager->getElements($ids) as $node) {
            if (!($node instanceof NodeElementInterface)) {
                continue;
            }
            $definition = SchemaDefinition::fromNodeElement($node);
            // plain arrays, the same as a JSON round trip gives
            /** @var array<string, mixed> $data */
            $data = json_decode(json_encode($definition->toCacheArray(), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
            $schemas[$definition->getName()] = $data;
        }

        return $schemas;
    }

    /**
     * The definition which is used to validate elements, see {@see BuiltInSchemaProvider::getEffectiveDefinition()}.
     */
    public function getEffective(string $name): ?SchemaDefinition
    {
        if (!array_key_exists($name, $this->effectiveMemo)) {
            $stored = $this->getStored($name);
            $this->effectiveMemo[$name] = null === $stored ? null : $this->builtInSchemaProvider->getEffectiveDefinition($stored);
        }

        return $this->effectiveMemo[$name];
    }

    /**
     * Schemas of types which exist since before schemas did, or of built-in types which `schema:sync` did not write
     * yet, are created when they are read for the first time. Reads of safe requests pass `$create = false`: they get
     * the definition which would be created, without id and without writing anything.
     *
     * @throws Client404NotFoundException if there is no such type
     */
    public function getStoredOrFail(string $name, bool $create = true): SchemaDefinition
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
        if (null !== $kind && !$create) {
            return null !== $builtIn && $builtIn->getKind() === $kind ? $builtIn : new SchemaDefinition($kind, $name);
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
     * @param bool $create false for safe requests, types without schema node are not found then
     *
     * @throws Client404NotFoundException
     */
    public function getIdOrFail(string $name, bool $create = true): Uuid
    {
        $id = $this->getStoredOrFail($name, $create)->getId();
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
            sprintf('MATCH (:Schema {id: $id})-[:%s]->(r:SchemaRevision) RETURN r.id AS id ORDER BY r.schemaVersion DESC SKIP $skip LIMIT $limit', BuiltInSchemaProvider::HAS_REVISION_TYPE),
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
     * The definition can be built from the stored schema, e.g. for a JSON Merge Patch: the closure is called while the
     * lock of the type is held, so no other change of the schema can happen in between.
     *
     * @param SchemaDefinitionArray|Closure(?SchemaDefinition): SchemaDefinitionArray $definition
     * @param int|null                                                                $expectedVersion the version which the client based the change on, if it stated one
     *
     * @throws Client400BadContentException
     * @throws Client409ConflictException   if the stored schema has another version than expected, or if the definition changes where existing values are stored
     * @throws Client423LockedException     if the databases of the type are being prepared for its schema, e.g. by a migration
     *
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     */
    public function save(string $name, array|Closure $definition, SchemaRevisionAction $action = SchemaRevisionAction::UPDATE, ?int $expectedVersion = null): SchemaDefinition
    {
        $kind = SchemaTypeNameHelper::getKindFromName($name);
        $stored = $this->getStored($name);
        if (null === $kind && null === $stored && !$this->isKnownType(ElementKind::NODE, $name) && !$this->isKnownType(ElementKind::RELATION, $name)) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("The type name '%s' is invalid, node labels are written in UpperCamelCase and relation types in SCREAMING_SNAKE_CASE.", $name));
        }
        $kind = $stored?->getKind() ?? $kind ?? (in_array($name, $this->graphStructureService->getRelationTypes(), true) ? ElementKind::RELATION : ElementKind::NODE);
        if (null === $stored) {
            $this->assertTypeNameIsUnique($name);
        }

        return $this->withLock($name, function () use ($name, $kind, $definition, $action, $expectedVersion): SchemaDefinition {
            // read again, the first read was not protected by the lock
            $stored = $this->loadFromDatabase($name);
            if (null !== $stored && $stored->getKind() !== $kind) {
                throw $this->client409ConflictExceptionFactory->createFromDetail(sprintf("The type name '%s' is used by a schema of another kind.", $name));
            }
            if (null !== $stored && null !== $expectedVersion && $stored->getVersion() !== $expectedVersion) {
                throw $this->client409ConflictExceptionFactory->createFromDetail(sprintf("version: the schema of '%s' has version %d, the body is based on version %d. Read the schema again and repeat the change.", $name, $stored->getVersion(), $expectedVersion));
            }
            if ($definition instanceof Closure) {
                $definition = $definition($stored);
            }
            $this->builtInSchemaProvider->assertNoConflicts($name, $kind, $definition);
            $builtIn = $this->builtInSchemaProvider->get($name);
            $properties = $definition['properties'];
            if (null !== $builtIn && $builtIn->getKind() === $kind) {
                $properties = BuiltInSchemaProvider::mergeProperties($properties, $builtIn->getProperties());
            }
            $base = $stored ?? new SchemaDefinition($kind, $name, builtIn: null !== $builtIn && $builtIn->getKind() === $kind);
            $next = $base->withDefinition($definition['mode'], $properties, $definition['files'], $definition['rules'] ?? [], $definition['placement'] ?? null, $definition['indices'] ?? null);

            $this->assertDatabasesSupportTheSchema($next);

            return $this->withTypeWriteLock($name, $kind, function () use ($stored, $next, $action): SchemaDefinition {
                $this->assertPlacementChangeIsPossible($stored, $next);

                return $this->writeAndApply($stored, $next, $action);
            });
        });
    }

    /**
     * Removes everything which clients defined, the schema of the type falls back to `auto` (or to the built-in
     * definition), without touching existing elements.
     *
     * @throws Client404NotFoundException
     * @throws Client409ConflictException
     * @throws Client423LockedException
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

            return $this->withTypeWriteLock($name, $stored->getKind(), function () use ($stored, $next): SchemaDefinition {
                $this->assertPlacementChangeIsPossible($stored, $next);

                return $this->writeAndApply($stored, $next, SchemaRevisionAction::RESET);
            });
        });
    }

    /**
     * Writes the schema and prepares the databases for it, see {@see SchemaImmediateApplyService}.
     */
    private function writeAndApply(?SchemaDefinition $before, SchemaDefinition $after, SchemaRevisionAction $action): SchemaDefinition
    {
        $written = $this->write($before, $after, $action);
        if ($written !== $before) {
            // the lock is refreshed before every call to the other databases, applying stops once it is lost
            $this->schemaImmediateApplyService->apply($written, fn (): bool => $this->refreshLock($after->getName()));
        }

        return $written;
    }

    /**
     * Type names have to be unique regardless of their case: the names of the search indices and of other database
     * objects are derived from them in lower case.
     *
     * @throws Client409ConflictException
     */
    private function assertTypeNameIsUnique(string $name): void
    {
        $other = SchemaTypeNameHelper::findCaseInsensitiveDuplicate($name, [
            ...$this->listNames(),
            ...$this->graphStructureService->getNodeTypes(),
            ...$this->graphStructureService->getRelationTypes(),
        ]);
        if (null !== $other) {
            throw $this->client409ConflictExceptionFactory->createFromDetail(sprintf("The type name '%s' differs from the existing type '%s' only in its case, type names have to be unique regardless of their case.", $name, $other));
        }
    }

    /**
     * Holds the write lock of the type while the callback runs: element writes of the type are refused meanwhile, so
     * the check whether values are stored and the changes of the databases can't race with them. The `default` schema
     * and the types of the API itself have no elements which clients write.
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     *
     * @throws Client423LockedException if the type is locked already, e.g. by a running migration
     */
    private function withTypeWriteLock(string $name, ElementKind $kind, callable $callback): mixed
    {
        if (ElementKind::DEFAULT === $kind || in_array($name, BuiltInSchemaProvider::MANAGED_TYPES, true)) {
            return $callback();
        }
        $token = $this->typeWriteLockService->acquire($name, TypeWriteLockService::SCHEMA_SAVE_TTL_IN_MILLISECONDS);
        if (null === $token) {
            throw $this->client423LockedExceptionFactory->createFromDetail(sprintf("The schema of '%s' can't be changed right now, the databases of the type are being prepared for its schema, e.g. by a running migration. Try again later.", $name));
        }
        $this->typeWriteLockTokens[$name] = $token;
        try {
            return $callback();
        } finally {
            unset($this->typeWriteLockTokens[$name]);
            $this->typeWriteLockService->release($name, $token);
        }
    }

    /**
     * Moving the data of existing elements to another database is not implemented yet. Changes of where properties are
     * stored are therefore only accepted if no existing value has to move:
     *
     * - the effective placement does not change, e.g. a property states the database where it is stored anyway,
     * - the changed properties have no stored values yet,
     * - changes of the placement of the whole type are accepted while the type has no elements.
     *
     * The type is locked for writes while this check and the save run, see {@see withTypeWriteLock()}.
     *
     * @throws Client409ConflictException
     *
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     * @SuppressWarnings("PHPMD.NPathComplexity")
     */
    private function assertPlacementChangeIsPossible(?SchemaDefinition $stored, SchemaDefinition $next): void
    {
        if (null === $stored) {
            return;
        }
        $before = $this->getPlacementSignature($stored);
        $after = $this->getPlacementSignature($next);
        if ($before === $after) {
            return;
        }
        if (ElementKind::DEFAULT === $stored->getKind()) {
            // the default placement applies to every type, whose values would have to move
            throw $this->client409ConflictExceptionFactory->createFromDetail("placement: the change would move where existing values of other types are stored, which is not supported yet. The placement of the 'default' schema can only be changed before the first element is written.");
        }
        $defaultPlacement = $this->getStored(BuiltInSchemaProvider::DEFAULT_SCHEMA_NAME)?->getPlacement();
        $layoutBefore = StorageLayout::fromSchema($stored, $defaultPlacement);
        $layoutAfter = StorageLayout::fromSchema($next, $defaultPlacement);

        $moving = [];
        $typeMoves = $layoutBefore->getEffectiveRoles() !== $layoutAfter->getEffectiveRoles() || $layoutBefore->isSearchedByDefault() !== $layoutAfter->isSearchedByDefault();
        if ($typeMoves) {
            $moving[] = 'placement';
        }
        foreach (array_unique([...array_keys($before['properties']), ...array_keys($after['properties'])]) as $propertyName) {
            if (($before['properties'][$propertyName] ?? null) === ($after['properties'][$propertyName] ?? null)) {
                continue;
            }
            $definitionBefore = $stored->getProperties()[$propertyName] ?? null;
            $definitionAfter = $next->getProperties()[$propertyName] ?? null;
            // a property which only one side defines is compared with its definition on the other side, without the
            // placement settings: that is where its values were stored or will be stored by the type of the value
            $definitionBefore ??= array_diff_key($definitionAfter ?? [], ['storage' => true, 'search' => true]);
            $definitionAfter ??= array_diff_key($definitionBefore, ['storage' => true, 'search' => true]);
            $placementBefore = $layoutBefore->getPlacementOfDefinition($definitionBefore);
            $placementAfter = $layoutAfter->getPlacementOfDefinition($definitionAfter);
            // a configured graph placement keeps long strings in the graph, without it they go to the document database
            $graphConfigurationChanges = StorageBackend::NEO4J === $placementAfter->storage && $placementBefore->configured !== $placementAfter->configured;
            if ($placementBefore->storage !== $placementAfter->storage || $placementBefore->search !== $placementAfter->search || $graphConfigurationChanges) {
                $moving[] = (string) $propertyName;
            }
        }
        if ([] === $moving) {
            return;
        }

        $blocked = [];
        if ($typeMoves) {
            if ($this->hasStoredValues($stored, null)) {
                $blocked[] = 'placement';
            }
        } else {
            foreach ($moving as $propertyName) {
                if ($this->hasStoredValues($stored, $propertyName)) {
                    $blocked[] = sprintf('properties.%s (storage, search)', $propertyName);
                }
            }
        }
        if ([] === $blocked) {
            return;
        }
        throw $this->client409ConflictExceptionFactory->createFromDetail(sprintf("%s: the change would move where existing values of the schema '%s' are stored, which is not supported yet. Where a property is stored can only be changed while no element has a value for it, the placement of the type only while the type has no elements.", implode(', ', $blocked), $stored->getName()));
    }

    /**
     * @throws Client400BadContentException
     */
    private function assertDatabasesSupportTheSchema(SchemaDefinition $schema): void
    {
        $problems = [];
        foreach ($this->schemaBackends as $backend) {
            array_push($problems, ...$backend->findSchemaProblems($schema));
        }
        if ([] !== $problems) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("The schema of '%s' can't be applied: %s", $schema->getName(), implode(' ', array_map(static fn (string $problem): string => ucfirst($problem), $problems))));
        }
    }

    private function hasStoredValues(SchemaDefinition $schema, ?string $property): bool
    {
        foreach ($this->schemaBackends as $backend) {
            if ($backend->hasStoredValues($schema, $property)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{placement: array<string, mixed>|null, properties: array<string, array<string, mixed>>}
     */
    private function getPlacementSignature(SchemaDefinition $schema): array
    {
        $properties = [];
        foreach ($schema->getProperties() as $name => $definition) {
            $settings = array_intersect_key($definition, ['storage' => true, 'search' => true]);
            if ([] !== $settings) {
                $properties[$name] = $settings;
            }
        }

        return ['placement' => $schema->getPlacement(), 'properties' => $properties];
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
            if (null === $this->getStored(BuiltInSchemaProvider::DEFAULT_SCHEMA_NAME)) {
                $this->createIfMissing(ElementKind::DEFAULT, BuiltInSchemaProvider::DEFAULT_SCHEMA_NAME);
            }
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

        if (null === $this->loadFromDatabase(BuiltInSchemaProvider::DEFAULT_SCHEMA_NAME)) {
            $this->createIfMissing(ElementKind::DEFAULT, BuiltInSchemaProvider::DEFAULT_SCHEMA_NAME);
            ++$created;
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

        // sync runs regularly on every instance, the compiled caches are only built again if something changed
        if ($created > 0 || $updated > 0) {
            $this->invalidateCache();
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
        $this->invalidateCache();
    }

    /**
     * Makes this and every other instance read the schemas again, call it after schemas were written by something
     * else than this service, like the backup load, or deleted.
     */
    public function invalidateCache(): void
    {
        $this->clearMemo();
        $this->schemaCacheService->invalidate();
    }

    private function createIfMissing(ElementKind $kind, string $name): void
    {
        $this->withLock($name, function () use ($kind, $name): void {
            $existing = $this->loadFromDatabase($name);
            if (null !== $existing) {
                $this->storedMemo[$name] = $existing;
                $this->knownNames[$name] = true;

                return;
            }
            $builtIn = $this->builtInSchemaProvider->get($name);
            $definition = null !== $builtIn && $builtIn->getKind() === $kind ? $builtIn : new SchemaDefinition($kind, $name);
            $definition = $definition->withId(Uuid::generate())->withVersion(1);
            $this->elementManager->create($definition->toNodeElement());
            $this->elementManager->flush();
            $this->invalidateCache();
            $this->storedMemo[$name] = $definition;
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
        $changes = $this->getChanges($before, $after);
        $builtIn = $this->builtInSchemaProvider->get($after->getName());
        $isBuiltIn = null !== $builtIn && $builtIn->getKind() === $after->getKind();
        $next = null === $before
            ? $after->withId(Uuid::generate())->withVersion(1)
            : $after->withVersion($before->getVersion() + 1);
        if (null === $before) {
            $this->elementManager->create($this->buildNode($next, $isBuiltIn));
        } else {
            // the stored node is changed, a merge of a node without its other properties would reset e.g. `createdAt`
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
            'schemaVersion' => $next->getVersion(),
            'action' => $action->value,
            'changes' => $changes,
            // a missing `_before` (the first revision) is returned as null, see SchemaResponseShapeHelper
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
        $this->invalidateCache();
        $this->storedMemo[$next->getName()] = $next;
        $this->knownNames[$next->getName()] = true;
        $this->logger->info('Schema changed.', [
            'schema' => $next->getName(),
            'kind' => $next->getKind()->value,
            'version' => $next->getVersion(),
            'action' => $action->value,
            'changes' => $changes,
        ]);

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
            return ['mode', 'files', 'rules', ...(null === $after->getPlacement() ? [] : ['placement']), ...(null === $after->getIndices() ? [] : ['indices']), ...array_map(static fn (string $name): string => 'properties.'.$name, array_keys($after->getProperties()))];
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
        if ($before->getPlacement() !== $after->getPlacement()) {
            $changes[] = 'placement';
        }
        if ($before->getIndices() !== $after->getIndices()) {
            $changes[] = 'indices';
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
        $token = $this->schemaLockService->acquire($name);
        if (null === $token) {
            throw $this->client409ConflictExceptionFactory->createFromDetail(sprintf("The schema of '%s' is currently changed by another request, try again.", $name));
        }
        $this->lockTokens[$name] = $token;
        try {
            return $callback();
        } finally {
            unset($this->lockTokens[$name]);
            $this->schemaLockService->release($name, $token);
        }
    }

    /**
     * @return bool false if the lock expired and may be held by another request
     */
    private function refreshLock(string $name): bool
    {
        $token = $this->lockTokens[$name] ?? null;
        if (null === $token) {
            return false;
        }
        $typeWriteLockToken = $this->typeWriteLockTokens[$name] ?? null;
        $typeWriteLockHeld = null === $typeWriteLockToken || $this->typeWriteLockService->refresh($name, $typeWriteLockToken, TypeWriteLockService::SCHEMA_SAVE_TTL_IN_MILLISECONDS);
        if ($this->schemaLockService->refresh($name, $token) && $typeWriteLockHeld) {
            return true;
        }
        $this->logger->warning('The schema lock expired before all additive steps were applied, the remaining steps are left to the migration.', ['schema' => $name]);

        return false;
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
}
