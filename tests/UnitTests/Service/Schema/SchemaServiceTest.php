<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Schema;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\Contract\SchemaBackendInterface;
use App\Exception\Client400BadContentException;
use App\Exception\Client404NotFoundException;
use App\Exception\Client409ConflictException;
use App\Exception\Client423LockedException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Factory\Exception\Client423LockedExceptionFactory;
use App\Factory\Type\RedisKeyFactory;
use App\Service\ElementManager;
use App\Service\GraphStructureService;
use App\Service\Schema\BuiltInSchemaProvider;
use App\Service\Schema\SchemaCacheService;
use App\Service\Schema\SchemaImmediateApplyService;
use App\Service\Schema\SchemaLockService;
use App\Service\Schema\SchemaService;
use App\Service\Schema\TypeWriteLockService;
use App\Type\ElementKind;
use App\Type\Schema\SchemaDefinition;
use App\Type\Schema\SchemaMode;
use App\Type\Uuid;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Laudis\Neo4j\Contracts\ClientInterface;
use Laudis\Neo4j\Databags\SummarizedResult;
use Laudis\Neo4j\Types\CypherMap;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Predis\Client as RedisClient;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;

/**
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 * @SuppressWarnings("PHPMD.TooManyFields")
 */
#[Small]
#[CoversClass(SchemaService::class)]
class SchemaServiceTest extends TestCase
{
    use ProphecyTrait;

    /** @var ObjectProphecy<ClientInterface> */
    private ObjectProphecy $client;
    /** @var ObjectProphecy<ElementManager> */
    private ObjectProphecy $elementManager;
    /** @var ObjectProphecy<RedisClient> */
    private ObjectProphecy $redis;
    /** @var ObjectProphecy<GraphStructureService> */
    private ObjectProphecy $graphStructureService;
    /** @var ObjectProphecy<SchemaImmediateApplyService> */
    private ObjectProphecy $immediateApply;
    private string $cacheDirectory = '';
    /** @var array<string, string> */
    private array $redisData = [];
    /** @var list<string> names of the schemas which were prepared for the databases */
    private array $applied = [];
    /** @var list<bool|null> what the lock callback of each immediate apply returned when called once */
    private array $keepLockResults = [];
    private bool $lockIsTakenOverOnRefresh = false;
    /** @var list<NodeElementInterface|RelationElementInterface> */
    private array $created = [];
    /** @var list<NodeElementInterface|RelationElementInterface> */
    private array $merged = [];
    private int $flushCount = 0;
    /** @var array<string, SchemaDefinition> schemas of the database, by name */
    private array $database = [];
    /** @var list<string> */
    private array $nodeTypes = [];
    /** @var list<string> */
    private array $relationTypes = [];
    private bool $redisLockIsFree = true;
    /** @var list<SchemaBackendInterface> */
    private array $backends = [];

    /**
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     * @SuppressWarnings("PHPMD.NPathComplexity")
     */
    protected function setUp(): void
    {
        $this->client = $this->prophesize(ClientInterface::class);
        $this->elementManager = $this->prophesize(ElementManager::class);
        $this->redis = $this->prophesize(RedisClient::class);
        $this->graphStructureService = $this->prophesize(GraphStructureService::class);
        $this->immediateApply = $this->prophesize(SchemaImmediateApplyService::class);
        $this->cacheDirectory = sys_get_temp_dir().'/ember-nexus-schema-cache-test-'.bin2hex(random_bytes(6));

        $test = $this;
        $this->client->runStatement(Argument::any())->will(function (array $args) use ($test): SummarizedResult {
            return $test->answerStatement($args[0]->getText(), $args[0]->getParameters());
        });

        $this->elementManager->create(Argument::any())->will(function (array $args) use ($test) {
            $test->created[] = $args[0];
            if ($args[0] instanceof NodeElementInterface && 'Schema' === $args[0]->getLabel()) {
                $definition = SchemaDefinition::fromNodeElement($args[0]);
                $test->database[$definition->getName()] = $definition;
            }

            return $this;
        });
        $this->elementManager->merge(Argument::any())->will(function (array $args) use ($test) {
            $test->merged[] = $args[0];
            if ($args[0] instanceof NodeElementInterface && 'Schema' === $args[0]->getLabel()) {
                $definition = SchemaDefinition::fromNodeElement($args[0]);
                $test->database[$definition->getName()] = $definition;
            }

            return $this;
        });
        $this->elementManager->flush()->will(function () use ($test) {
            ++$test->flushCount;

            return $this;
        });
        $this->elementManager->getElement(Argument::any())->will(function (array $args) use ($test) {
            foreach ($test->database as $definition) {
                if ($definition->getId()?->toString() === $args[0]->toString()) {
                    return $definition->toNodeElement()->addProperties(['createdAt' => '2026-01-01T00:00:00+00:00']);
                }
            }

            return null;
        });

        $this->redis->get(Argument::type('string'))->will(function (array $args) use ($test) {
            return $test->redisData[$args[0]] ?? null;
        });
        $this->redis->set(Argument::type('string'), Argument::cetera())->will(function (array $args) use ($test) {
            if (!$test->redisLockIsFree || (in_array('NX', $args, true) && isset($test->redisData[$args[0]]))) {
                return null;
            }
            $test->redisData[$args[0]] = $args[1];

            return 'OK';
        });
        $this->redis->setnx(Argument::type('string'), Argument::type('string'))->will(function (array $args) use ($test) {
            if (isset($test->redisData[$args[0]])) {
                return 0;
            }
            $test->redisData[$args[0]] = $args[1];

            return 1;
        });
        $this->redis->incr(Argument::type('string'))->will(function (array $args) use ($test) {
            return (int) ($test->redisData[$args[0]] = (string) ((int) ($test->redisData[$args[0]] ?? 0) + 1));
        });
        $this->redis->eval(Argument::type('string'), 1, Argument::type('string'), Argument::type('string'), Argument::type('string'))->will(function (array $args) use ($test) {
            // the refresh script of the schema lock: a new TTL if the token still owns the key
            if ($test->lockIsTakenOverOnRefresh) {
                // the lock expired and somebody else got it
                $test->redisData[$args[2]] = 'other';
            }

            return ($test->redisData[$args[2]] ?? null) === $args[3] ? 1 : 0;
        });
        $this->redis->del(Argument::any())->will(function (array $args) use ($test) {
            foreach ($args[0] as $key) {
                unset($test->redisData[$key]);
            }

            return 1;
        });

        $this->graphStructureService->getNodeTypes()->will(fn (): array => $test->nodeTypes);
        $this->graphStructureService->getRelationTypes()->will(fn (): array => $test->relationTypes);
        $this->graphStructureService->refresh();

        $this->elementManager->getElements(Argument::any())->will(function (array $args) use ($test) {
            $nodes = [];
            foreach ($args[0] as $id) {
                foreach ($test->database as $definition) {
                    if ($definition->getId()?->toString() === $id->toString()) {
                        $nodes[] = $definition->toNodeElement()->addProperties(['createdAt' => '2026-01-01T00:00:00+00:00']);
                    }
                }
            }

            return $nodes;
        });
        $this->immediateApply->apply(Argument::cetera())->will(function (array $args) use ($test): int {
            $test->applied[] = $args[0]->getName();
            // like the real service, which refreshes the lock before every step
            $test->keepLockResults[] = isset($args[1]) ? $args[1]() : null;

            return 0;
        });
    }

    /**
     * @param array<string, mixed> $parameters
     */
    public function answerStatement(string $text, array $parameters): SummarizedResult
    {
        $summary = null;
        $rows = [];
        if (str_contains($text, 'MATCH (s:Schema {name: $name}) RETURN s.id AS id')) {
            $definition = $this->database[(string) $parameters['name']] ?? null;
            if (null !== $definition && null !== $definition->getId()) {
                $rows[] = ['id' => $definition->getId()->toString()];
            }
        } elseif (str_contains($text, 'count(s) AS total')) {
            $rows[] = ['total' => count($this->database)];
        } elseif (str_contains($text, 'count(r) AS total')) {
            $rows[] = ['total' => 12];
        } elseif (str_contains($text, 'MATCH (s:Schema) RETURN s.id AS id')) {
            foreach ($this->database as $definition) {
                $rows[] = ['id' => $definition->getId()?->toString()];
            }
        } elseif (str_contains($text, 'RETURN r.id AS id')) {
            $rows[] = ['id' => '02IiNr0G8viOVKjLw41bTmqWXhQO5wSOGT8mk'];
        }

        return new SummarizedResult($summary, array_map(static fn (array $row) => new CypherMap($row), $rows));
    }

    private function createService(int $lockWaitInMilliseconds = 0): SchemaService
    {
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())->willReturn('http://example.com/error');
        $configuration = $this->prophesize(EmberNexusConfiguration::class);
        $configuration->getRegisterUniqueIdentifier()->willReturn('email');
        $entityManager = $this->prophesize(CypherEntityManager::class);
        $entityManager->getClient()->willReturn($this->client->reveal());

        return new SchemaService(
            $entityManager->reveal(),
            $this->elementManager->reveal(),
            new SchemaLockService($this->redis->reveal(), new RedisKeyFactory(), $lockWaitInMilliseconds),
            $this->createCache(),
            $this->immediateApply->reveal(),
            new BuiltInSchemaProvider($configuration->reveal(), new Client400BadContentExceptionFactory($urlGenerator->reveal())),
            $this->graphStructureService->reveal(),
            new NullLogger(),
            new TypeWriteLockService($this->redis->reveal(), new RedisKeyFactory(), new Client423LockedExceptionFactory($urlGenerator->reveal())),
            $this->backends,
            new Client400BadContentExceptionFactory($urlGenerator->reveal()),
            new Client404NotFoundExceptionFactory($urlGenerator->reveal()),
            new Client409ConflictExceptionFactory($urlGenerator->reveal()),
            new Client423LockedExceptionFactory($urlGenerator->reveal()),
        );
    }

    private function createCache(): SchemaCacheService
    {
        return new SchemaCacheService($this->redis->reveal(), new RedisKeyFactory(), new NullLogger(), $this->cacheDirectory);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->cacheDirectory.'/schemas/*') ?: [] as $file) {
            unlink($file);
        }
        is_dir($this->cacheDirectory.'/schemas') && rmdir($this->cacheDirectory.'/schemas');
        is_dir($this->cacheDirectory) && rmdir($this->cacheDirectory);
    }

    /**
     * @param array<string, array<string, mixed>> $properties
     */
    private function store(string $name, SchemaMode $mode = SchemaMode::AUTO, array $properties = [], ElementKind $kind = ElementKind::NODE, int $version = 1, ?string $id = null): SchemaDefinition
    {
        return $this->database[$name] = new SchemaDefinition($kind, $name, $mode, $properties, null, $version, false, $id ? Uuid::fromString($id) : Uuid::generate());
    }

    /**
     * @return array{mode: SchemaMode, properties: array<string, array<string, mixed>>, files: array<string, mixed>|null}
     */
    private function definition(SchemaMode $mode = SchemaMode::PARTIAL, string $property = 'title'): array
    {
        return ['mode' => $mode, 'properties' => [$property => ['type' => 'string', 'required' => false]], 'files' => null];
    }

    /**
     * @return list<NodeElementInterface>
     */
    private function createdNodes(string $label): array
    {
        return array_values(array_filter($this->created, static fn (object $element): bool => $element instanceof NodeElementInterface && $label === $element->getLabel()));
    }

    public function testSavingANewSchemaCreatesTheNodeTheRevisionAndTheRelation(): void
    {
        $schema = $this->createService()->save('Book', $this->definition());

        $this->assertSame(1, $schema->getVersion());
        $this->assertSame(ElementKind::NODE, $schema->getKind());
        $this->assertFalse($schema->isBuiltIn());
        $this->assertCount(3, $this->created);
        [$node, $revision, $relation] = $this->created;
        $this->assertSame('Schema', $node->getLabel());
        $this->assertSame('Book', $node->getProperty('name'));
        $this->assertSame('partial', $node->getProperty('mode'));
        $this->assertSame('SchemaRevision', $revision->getLabel());
        $this->assertSame('Book', $revision->getProperty('schemaName'));
        $this->assertSame('update', $revision->getProperty('action'));
        $this->assertSame(1, $revision->getProperty('schemaVersion'));
        $this->assertNull($revision->getProperty('_before'));
        $this->assertSame('partial', $revision->getProperty('_after')['mode']);
        $this->assertSame(['mode', 'files', 'rules', 'properties.title'], $revision->getProperty('changes'));
        $this->assertSame('HAS_REVISION', $relation->getType());
        $this->assertSame($node->getId()?->toString(), $relation->getStart()?->toString());
        $this->assertSame($revision->getId()?->toString(), $relation->getEnd()?->toString());
        $this->assertSame(1, $this->flushCount);
        $this->assertSame(['Book'], $this->applied, 'the databases are prepared for the saved schema');
        $this->assertSame($schema->getId()?->toString(), $node->getId()?->toString());
    }

    public function testSavingAnExistingSchemaChangesTheStoredNode(): void
    {
        $stored = $this->store('Book', SchemaMode::PARTIAL, ['title' => ['type' => 'string', 'required' => false]], version: 4);

        $schema = $this->createService()->save('Book', $this->definition(SchemaMode::STRICT, 'subtitle'));

        $this->assertSame(5, $schema->getVersion());
        $this->assertSame($stored->getId()?->toString(), $schema->getId()?->toString());
        $this->assertCount(1, $this->merged);
        $this->assertSame('2026-01-01T00:00:00+00:00', $this->merged[0]->getProperty('createdAt'), 'the other properties of the node are kept');
        $this->assertSame('strict', $this->merged[0]->getProperty('mode'));
        $this->assertSame(5, $this->merged[0]->getProperty('version'));
        $this->assertCount(2, $this->created);
        $this->assertSame(['mode', 'properties.subtitle', 'properties.title'], $this->created[0]->getProperty('changes'));
        $this->assertSame('partial', $this->created[0]->getProperty('_before')['mode']);
        $this->assertSame($stored->getId()?->toString(), $this->created[1]->getStart()?->toString());
    }

    public function testSavingTheStoredDefinitionAgainWritesNothing(): void
    {
        $stored = $this->store('Book', SchemaMode::PARTIAL, $this->definition()['properties']);

        $schema = $this->createService()->save('Book', $this->definition());

        $this->assertSame($stored->getId()?->toString(), $schema->getId()?->toString());
        $this->assertSame($stored->getVersion(), $schema->getVersion());
        $this->assertSame([], $this->created);
        $this->assertSame([], $this->merged);
        $this->assertSame(0, $this->flushCount);
    }

    public function testNewTypesHaveToFollowTheNamingRules(): void
    {
        $this->expectException(Client400BadContentException::class);
        $this->createService()->save('book', $this->definition());
    }

    public function testExistingTypesMayBreakTheNamingRules(): void
    {
        $this->nodeTypes = ['book'];

        $schema = $this->createService()->save('book', $this->definition());

        $this->assertSame(ElementKind::NODE, $schema->getKind());
        $this->assertSame('book', $schema->getName());
    }

    public function testRelationTypesAreSavedAsRelations(): void
    {
        $this->assertSame(ElementKind::RELATION, $this->createService()->save('HAS_TAG', ['mode' => SchemaMode::AUTO, 'properties' => [], 'files' => null])->getKind());

        $this->relationTypes = ['related'];
        $this->assertSame(ElementKind::RELATION, $this->createService()->save('related', ['mode' => SchemaMode::AUTO, 'properties' => [], 'files' => null])->getKind());
    }

    public function testBuiltInPropertiesCanNotBeOverruled(): void
    {
        $this->expectException(Client400BadContentException::class);
        $this->createService()->save('User', ['mode' => SchemaMode::PARTIAL, 'properties' => ['email' => ['type' => 'string', 'required' => true]], 'files' => null]);
    }

    public function testBuiltInPropertiesAreAddedToExtensions(): void
    {
        $schema = $this->createService()->save('User', $this->definition(SchemaMode::PARTIAL, 'nickname'));

        $this->assertTrue($schema->isBuiltIn());
        $this->assertSame(['nickname', 'email'], array_keys($schema->getProperties()));
        $this->assertTrue($this->created[0]->getProperty('builtIn'));
    }

    public function testSchemasOfTheSameNameAndAnotherKindConflict(): void
    {
        $this->store('Book', kind: ElementKind::RELATION);
        $service = $this->createService();
        // the schema is created by another request between the check and the lock
        $this->redisData = [];
        $stored = $this->database['Book'];
        unset($this->database['Book']);
        $this->nodeTypes = ['Book'];
        $this->database['Book'] = $stored->withVersion(1);

        $schema = $service->save('Book', $this->definition());

        $this->assertSame(ElementKind::RELATION, $schema->getKind(), 'the kind of the stored schema wins');
    }

    public function testLockWhichIsHeldTooLongIsAConflict(): void
    {
        $this->redisLockIsFree = false;

        $this->expectException(Client409ConflictException::class);
        $this->createService(0)->save('Book', $this->definition());
    }

    public function testLockIsReleasedAfterwards(): void
    {
        $this->createService()->save('Book', $this->definition());

        $this->redis->del(['lock:schema:Book'])->shouldHaveBeenCalled();
    }

    public function testImmediateApplyRefreshesTheLock(): void
    {
        $this->createService()->save('Book', $this->definition());

        $this->assertSame([true], $this->keepLockResults);
        $this->redis->eval(Argument::containingString('pexpire'), 1, 'lock:schema:Book', Argument::type('string'), Argument::type('string'))->shouldHaveBeenCalledOnce();
    }

    public function testImmediateApplyStopsWhenTheLockIsLost(): void
    {
        $this->lockIsTakenOverOnRefresh = true;

        $this->createService()->save('Book', $this->definition());

        $this->assertSame([false], $this->keepLockResults);
        $this->assertSame('other', $this->redisData['lock:schema:Book'], 'the lock of the other request is not released');
    }

    public function testResetRemovesTheDefinition(): void
    {
        $this->store('Book', SchemaMode::STRICT, $this->definition()['properties'], version: 2);

        $schema = $this->createService()->resetToDefault('Book');

        $this->assertSame(SchemaMode::AUTO, $schema->getMode());
        $this->assertSame([], $schema->getProperties());
        $this->assertSame(3, $schema->getVersion());
        $this->assertSame('reset', $this->created[0]->getProperty('action'));
    }

    public function testResetOfABuiltInSchemaKeepsTheBuiltInPart(): void
    {
        $this->store('User', SchemaMode::STRICT, ['nickname' => ['type' => 'string', 'required' => false]]);

        $schema = $this->createService()->resetToDefault('User');

        $this->assertSame(SchemaMode::PARTIAL, $schema->getMode());
        $this->assertSame(['email'], array_keys($schema->getProperties()));
    }

    public function testResetOfAnUnknownSchemaIsNotFound(): void
    {
        $this->expectException(Client404NotFoundException::class);
        $this->createService()->resetToDefault('Book');
    }

    public function testStoredSchemasAreCached(): void
    {
        $this->store('Book', SchemaMode::PARTIAL, $this->definition()['properties'], version: 7);
        $service = $this->createService();

        $this->assertSame(7, $service->getStored('Book')?->getVersion());
        unset($this->database['Book']);
        $this->assertSame(7, $service->getStored('Book')?->getVersion(), 'answered from the memo');
        $service->forget('Book');
        $this->assertNull($service->getStored('Book'));
    }

    public function testDefinitionsAreReadOncePerRequest(): void
    {
        $this->store('Book', SchemaMode::PARTIAL, $this->definition()['properties']);
        $service = $this->createService();

        $this->assertSame($service->getStored('Book'), $service->getStored('Book'));
        $this->assertSame($service->getEffective('Book'), $service->getEffective('Book'));
        $this->assertNull($service->getStored('Missing'));
        $this->assertNull($service->getEffective('Missing'));
        $this->assertCount(1, glob($this->cacheDirectory.'/schemas/schemas-*.cache') ?: []);
    }

    public function testTheMemoIsClearedByResetAndForget(): void
    {
        $this->store('Book', version: 1);
        $service = $this->createService();
        $this->assertSame(1, $service->getStored('Book')?->getVersion());

        $this->database['Book'] = $this->database['Book']->withVersion(2);
        $this->assertSame(1, $service->getStored('Book')?->getVersion(), 'remembered');
        $service->reset();
        $this->assertSame(1, $service->getStored('Book')?->getVersion(), 'the compiled file of the generation is still used');
        $service->forget('Book');
        $this->assertSame(2, $service->getStored('Book')?->getVersion(), 'the generation changed, the file is built again');
    }

    public function testTypesWithoutSchemaAreAnsweredFromTheCompiledFile(): void
    {
        $this->store('Book');
        $service = $this->createService();
        $service->getStored('Book');
        // not even a lookup for the type is needed, the file holds all schemas
        $this->database['Ghost'] = new SchemaDefinition(ElementKind::NODE, 'Ghost', id: Uuid::generate());

        $this->assertNull($this->createService()->getStored('Ghost'));
    }

    public function testWritingASchemaChangesTheGeneration(): void
    {
        $service = $this->createService();
        $service->getStored('Book');
        $before = $this->redisData['schema-generation'];

        $service->save('Book', $this->definition());

        $this->assertGreaterThan((int) $before, (int) $this->redisData['schema-generation']);
        $this->assertSame('Book', $service->getStored('Book')?->getName());
        $this->assertSame('Book', $this->createService()->getStored('Book')?->getName(), 'other requests read the new generation');
    }

    public function testInvalidatingTheCacheChangesTheGeneration(): void
    {
        $service = $this->createService();
        $service->getStored('Book');
        $before = (int) $this->redisData['schema-generation'];

        $service->invalidateCache();

        $this->assertSame($before + 1, (int) $this->redisData['schema-generation']);
    }

    public function testSavingTheStoredDefinitionAgainDoesNotPrepareTheDatabases(): void
    {
        $this->store('Book', SchemaMode::PARTIAL, $this->definition()['properties']);
        $this->createService()->save('Book', $this->definition());

        $this->assertSame([], $this->applied);
    }

    public function testResettingASchemaPreparesTheDatabases(): void
    {
        $this->store('Book', SchemaMode::PARTIAL, $this->definition()['properties']);
        $this->createService()->resetToDefault('Book');

        $this->assertSame(['Book'], $this->applied);
    }

    public function testSchemasAreReadFromTheDatabaseIfTheCacheIsNotAvailable(): void
    {
        $this->store('Book');
        $this->redis->get('schema-generation')->willThrow(new RuntimeException('Redis is down'));

        $service = $this->createService();
        $this->assertSame('Book', $service->getStored('Book')?->getName());
        $this->assertNull($service->getStored('Missing'));
        $this->assertSame([], glob($this->cacheDirectory.'/schemas/schemas-*.cache') ?: []);
    }

    public function testBrokenCacheEntriesAreIgnored(): void
    {
        $this->store('Book');
        $this->createService()->getStored('Book');
        $file = glob($this->cacheDirectory.'/schemas/schemas-*.cache')[0];
        file_put_contents($file, 'broken');

        $this->assertSame('Book', $this->createService()->getStored('Book')?->getName(), 'a broken file is built again');
    }

    public function testEffectiveDefinitionContainsTheBuiltInProperties(): void
    {
        $this->store('User', SchemaMode::AUTO);
        $service = $this->createService();

        $this->assertSame(SchemaMode::PARTIAL, $service->getEffective('User')?->getMode());
        $this->assertNull($service->getEffective('Missing'));
    }

    public function testStoredOrFailOfAnUnknownTypeIsNotFound(): void
    {
        $this->expectException(Client404NotFoundException::class);
        $this->createService()->getStoredOrFail('Missing');
    }

    public function testStoredOrFailCreatesTheSchemaOfAnExistingType(): void
    {
        $this->relationTypes = ['RELATED'];

        $schema = $this->createService()->getStoredOrFail('RELATED');

        $this->assertSame(ElementKind::RELATION, $schema->getKind());
        $this->assertSame(SchemaMode::AUTO, $schema->getMode());
        $this->assertCount(1, $this->createdNodes('Schema'));
        $this->assertSame(1, $this->flushCount);
    }

    public function testStoredOrFailCreatesTheSchemaOfABuiltInType(): void
    {
        $schema = $this->createService()->getStoredOrFail('SavedSearch');

        $this->assertTrue($schema->isBuiltIn());
        $this->assertSame(['query'], array_keys($schema->getProperties()));
    }

    public function testStoredOrFailDoesNotCreateWhileBackupsAreLoaded(): void
    {
        $service = $this->createService();
        $service->setImplicitCreationEnabled(false);

        $this->expectException(Client404NotFoundException::class);
        $service->getStoredOrFail('SavedSearch');
    }

    public function testIdOfASchema(): void
    {
        $stored = $this->store('Book');

        $this->assertSame($stored->getId()?->toString(), $this->createService()->getIdOrFail('Book')->toString());
    }

    public function testKnownTypes(): void
    {
        $this->nodeTypes = ['Data'];
        $this->relationTypes = ['RELATED'];
        $this->store('Book');
        $service = $this->createService();

        $this->assertTrue($service->isKnownType(ElementKind::NODE, 'Data'));
        $this->assertTrue($service->isKnownType(ElementKind::RELATION, 'RELATED'));
        $this->assertTrue($service->isKnownType(ElementKind::NODE, 'Book'));
        $this->assertFalse($service->isKnownType(ElementKind::RELATION, 'Data'));
        $this->assertFalse($service->isKnownType(ElementKind::NODE, 'Other'));
    }

    public function testEnsuringTheSchemaOfANewTypeCreatesItAndTheSchemasOfTheSchemaTypes(): void
    {
        $service = $this->createService();

        $service->ensureSchemaForType(ElementKind::NODE, 'Data');

        $this->assertSame(['Data', 'default', 'Schema', 'SchemaRevision', 'HAS_REVISION'], array_map(static fn (NodeElementInterface $node): mixed => $node->getProperty('name'), $this->createdNodes('Schema')));
        $this->assertSame(ElementKind::RELATION, $this->database['HAS_REVISION']->getKind());
        $this->assertSame(ElementKind::NODE, $this->database['Data']->getKind());
        $this->assertSame([], $this->createdNodes('SchemaRevision'), 'implicit schemas have no revision');
    }

    public function testEnsuringTheSchemaOfAKnownTypeDoesNothing(): void
    {
        $this->store('Data');
        $service = $this->createService();

        $service->ensureSchemaForType(ElementKind::NODE, 'Data');
        $service->ensureSchemaForType(ElementKind::NODE, 'Data');

        $this->assertSame([], $this->created);
        $this->client->runStatement(Argument::any())->shouldHaveBeenCalledTimes(1);
    }

    public function testEnsuringTheSchemaIsSwitchedOffWhileBackupsAreLoaded(): void
    {
        $service = $this->createService();
        $service->setImplicitCreationEnabled(false);

        $service->ensureSchemaForType(ElementKind::NODE, 'Data');

        $this->assertSame([], $this->created);
    }

    public function testEnsuringTheSchemaDoesNotCreateSchemasWhichExist(): void
    {
        $this->store('Schema');
        $this->store('SchemaRevision');
        $this->store('HAS_REVISION', kind: ElementKind::RELATION);

        $this->createService()->ensureSchemaForType(ElementKind::NODE, 'Data');

        $this->assertSame(['Data', 'default'], array_map(static fn (NodeElementInterface $node): mixed => $node->getProperty('name'), $this->createdNodes('Schema')));
    }

    public function testResetOfTheServiceForgetsKnownNames(): void
    {
        $this->store('Data');
        $service = $this->createService();
        $service->ensureSchemaForType(ElementKind::NODE, 'Data');
        unset($this->database['Data']);
        $service->forget('Data');
        $service->reset();

        $service->ensureSchemaForType(ElementKind::NODE, 'Data');

        $this->assertSame('Data', $this->createdNodes('Schema')[0]->getProperty('name'));
    }

    public function testListingSchemas(): void
    {
        $first = $this->store('A1');
        $second = $this->store('B1');

        $page = $this->createService()->listIds(1, 25);

        $this->assertSame(2, $page['total']);
        $this->assertSame([$first->getId()?->toString(), $second->getId()?->toString()], array_map(static fn (Uuid $id): string => $id->toString(), $page['ids']));
    }

    public function testListingRevisions(): void
    {
        $schema = $this->store('Book');

        $page = $this->createService()->listRevisionIds($schema, 2, 5);

        $this->assertSame(12, $page['total']);
        $this->assertCount(1, $page['ids']);
    }

    public function testSyncCreatesBuiltInSchemasAndSchemasOfExistingTypes(): void
    {
        $this->nodeTypes = ['Data', 'User'];
        $this->relationTypes = ['RELATED', 'OWNS'];
        $service = $this->createService();
        $progress = [];

        $result = $service->sync(static function (string $name) use (&$progress): void {
            $progress[] = $name;
        });

        $builtInCount = count(array_filter($this->database, static fn (SchemaDefinition $definition): bool => $definition->isBuiltIn()));
        $this->assertSame(12, $builtInCount);
        $this->assertSame(['Data', 'RELATED', 'OWNS'], $progress);
        $this->assertSame(['created' => 16, 'updated' => 0, 'unchanged' => 0], $result);
        $this->assertSame(ElementKind::RELATION, $this->database['OWNS']->getKind());
        $this->assertSame(ElementKind::NODE, $this->database['Data']->getKind());
    }

    public function testSyncRepairsStoredBuiltInSchemasAndKeepsExtensions(): void
    {
        $this->nodeTypes = ['User'];
        $service = $this->createService();
        $service->sync();
        $user = $this->database['User'];
        $this->database['User'] = $user->withDefinition(SchemaMode::AUTO, ['nickname' => ['type' => 'string', 'required' => false]], ['maxSize' => 5]);
        $service->forget('User');
        $this->created = [];

        $result = $service->sync();

        $this->assertSame(1, $result['updated']);
        $this->assertSame(11, $result['unchanged']);
        $this->assertSame(0, $result['created']);
        $this->assertCount(1, $this->merged);
        $this->assertSame('partial', $this->merged[0]->getProperty('mode'));
        $this->assertSame(['maxSize' => 5], $this->merged[0]->getProperty('files'));
        $this->assertSame('sync', $this->created[0]->getProperty('action'));
    }

    public function testSyncOfUpToDateSchemasWritesNothing(): void
    {
        $service = $this->createService();
        $service->sync();
        $this->created = [];
        $this->merged = [];
        $generation = $this->redisData['schema-generation'] ?? null;

        $result = $service->sync();

        $this->assertSame(['created' => 0, 'updated' => 0, 'unchanged' => 12], $result);
        $this->assertSame([], $this->created);
        $this->assertSame([], $this->merged);
        $this->assertSame($generation, $this->redisData['schema-generation'] ?? null, 'the compiled caches stay valid');
    }

    public function testNewSchemasMayDefineWhereTheirPropertiesAreStored(): void
    {
        $definition = ['mode' => SchemaMode::PARTIAL, 'properties' => ['where' => ['type' => 'point', 'required' => false, 'storage' => 'graph']], 'files' => null, 'placement' => ['roles' => ['geo' => 'document']]];

        $schema = $this->createService()->save('Place', $definition);

        $this->assertSame(['roles' => ['geo' => 'document']], $schema->getPlacement());
        $this->assertSame('graph', $schema->getProperties()['where']['storage']);
    }

    /**
     * @param list<string|null> $propertiesWithValues top-level properties with stored values, null for "the type has elements"
     */
    private function useBackendWithValues(array $propertiesWithValues): void
    {
        $this->backends = [new class($propertiesWithValues) implements SchemaBackendInterface {
            /**
             * @param list<string|null> $propertiesWithValues
             */
            public function __construct(private array $propertiesWithValues)
            {
            }

            public function getTarget(): string
            {
                return 'test';
            }

            public function plan(SchemaDefinition $schema): array
            {
                return [];
            }

            public function isAdditive(array $step): bool
            {
                return false;
            }

            public function execute(array $step): void
            {
            }

            public function findSchemaProblems(SchemaDefinition $schema): array
            {
                return [];
            }

            public function hasStoredValues(SchemaDefinition $schema, ?string $property): bool
            {
                return in_array($property, $this->propertiesWithValues, true);
            }
        }];
    }

    public function testChangingWhereStoredValuesAreKeptIsAConflict(): void
    {
        $this->store('Place', SchemaMode::PARTIAL, ['where' => ['type' => 'point', 'required' => false]]);
        $this->useBackendWithValues(['where', null]);
        $service = $this->createService();

        foreach ([
            ['properties' => ['where' => ['type' => 'point', 'required' => false, 'storage' => 'graph']], 'placement' => null],
            ['properties' => ['where' => ['type' => 'point', 'required' => false]], 'placement' => ['roles' => ['geo' => 'graph']]],
            ['properties' => ['where' => ['type' => 'point', 'required' => false, 'search' => false]], 'placement' => null],
        ] as $change) {
            try {
                $service->save('Place', ['mode' => SchemaMode::PARTIAL, 'files' => null, ...$change]);
                $this->fail('The change should be refused.');
            } catch (Client409ConflictException $exception) {
                $expected = null === $change['placement'] ? 'properties.where' : 'placement';
                $this->assertStringStartsWith($expected, $exception->getDetail(), 'the detail starts with what would change');
                $this->assertStringContainsString('not supported yet', $exception->getDetail());
            }
        }
    }

    public function testStatingTheDatabaseWhereAPropertyIsStoredAnywayIsNoChange(): void
    {
        $this->store('Place', SchemaMode::PARTIAL, ['where' => ['type' => 'point', 'required' => false]]);
        $this->useBackendWithValues(['where', null]);

        // geo values are stored in the document database by default
        $schema = $this->createService()->save('Place', ['mode' => SchemaMode::PARTIAL, 'files' => null, 'properties' => ['where' => ['type' => 'point', 'required' => false, 'storage' => 'document', 'search' => true]], 'placement' => ['roles' => ['geo' => 'document']]]);

        $this->assertSame(2, $schema->getVersion());
    }

    public function testPropertiesWithoutStoredValuesCanBeMoved(): void
    {
        $this->store('Place', SchemaMode::PARTIAL, ['where' => ['type' => 'point', 'required' => false], 'name' => ['type' => 'string', 'required' => false]]);
        // other properties have values, the moved ones don't
        $this->useBackendWithValues(['name', null]);

        $schema = $this->createService()->save('Place', ['mode' => SchemaMode::PARTIAL, 'files' => null, 'properties' => [
            'where' => ['type' => 'point', 'required' => false, 'storage' => 'graph'],
            'name' => ['type' => 'string', 'required' => false],
            'added' => ['type' => 'string', 'required' => false, 'storage' => 'document'],
        ]]);

        $this->assertSame(2, $schema->getVersion());
    }

    public function testThePlacementOfATypeCanBeChangedWhileItHasNoElements(): void
    {
        $this->store('Place', SchemaMode::PARTIAL, ['where' => ['type' => 'point', 'required' => false]]);
        $this->useBackendWithValues([]);

        $schema = $this->createService()->save('Place', ['mode' => SchemaMode::PARTIAL, 'files' => null, 'properties' => ['where' => ['type' => 'point', 'required' => false]], 'placement' => ['search' => false]]);

        $this->assertSame(2, $schema->getVersion());
    }

    public function testThePlacementOfTheDefaultSchemaCanNotBeChanged(): void
    {
        $this->store('default', SchemaMode::AUTO, [], ElementKind::DEFAULT);

        $this->expectException(Client409ConflictException::class);
        $this->createService()->save('default', ['mode' => SchemaMode::AUTO, 'files' => null, 'properties' => [], 'placement' => ['search' => false]]);
    }

    public function testSchemasWithPlacementCanBeSavedAgainButNotChanged(): void
    {
        $definition = ['mode' => SchemaMode::PARTIAL, 'properties' => ['where' => ['type' => 'point', 'required' => false, 'storage' => 'graph']], 'files' => null, 'placement' => ['search' => false]];
        $this->useBackendWithValues(['where', null]);
        $service = $this->createService();
        $service->save('Place', $definition);

        $this->assertSame(1, $service->save('Place', $definition)->getVersion());
        $this->expectException(Client409ConflictException::class);
        $service->save('Place', [...$definition, 'placement' => null]);
    }

    public function testSavingLocksTheTypeForWritesAndReleasesItAfterwards(): void
    {
        $locked = [];
        $test = $this;
        $this->immediateApply->apply(Argument::cetera())->will(function () use ($test, &$locked): int {
            $locked[] = isset($test->redisData['lock:type-write:Book']);

            return 0;
        });

        $this->createService()->save('Book', $this->definition());

        $this->assertSame([true], $locked);
        $this->assertArrayNotHasKey('lock:type-write:Book', $this->redisData);
    }

    public function testSavingWhileTheTypeIsLockedIsRefused(): void
    {
        $this->redisData['lock:type-write:Book'] = 'migration';

        $this->expectException(Client423LockedException::class);
        $this->createService()->save('Book', $this->definition());
    }

    public function testTheVersionIsComparedWhileTheLockIsHeld(): void
    {
        $this->store('Book', SchemaMode::PARTIAL, ['title' => ['type' => 'string', 'required' => false]], version: 3);
        $service = $this->createService();

        $this->assertSame(4, $service->save('Book', $this->definition(SchemaMode::STRICT), expectedVersion: 3)->getVersion());
        $this->expectException(Client409ConflictException::class);
        $service->save('Book', $this->definition(SchemaMode::PARTIAL), expectedVersion: 3);
    }

    public function testADefinitionClosureGetsTheSchemaAsStoredUnderTheLock(): void
    {
        $this->store('Book', SchemaMode::PARTIAL, ['title' => ['type' => 'string', 'required' => false]], version: 2);
        $given = null;

        $schema = $this->createService()->save('Book', function (?SchemaDefinition $stored) use (&$given): array {
            $given = $stored?->getVersion();

            return ['mode' => SchemaMode::STRICT, 'properties' => $stored?->getProperties() ?? [], 'files' => null];
        });

        $this->assertSame(2, $given);
        $this->assertSame(SchemaMode::STRICT, $schema->getMode());
    }

    public function testNewTypesHaveToDifferFromExistingOnesInMoreThanTheirCase(): void
    {
        $this->nodeTypes = ['MyType'];

        $this->expectException(Client409ConflictException::class);
        $this->createService()->save('Mytype', $this->definition());
    }

    public function testOtherChangesOfSchemasWithoutPlacementStillWork(): void
    {
        $this->store('Place', SchemaMode::PARTIAL, ['name' => ['type' => 'string', 'required' => false]]);

        $schema = $this->createService()->save('Place', ['mode' => SchemaMode::STRICT, 'properties' => ['name' => ['type' => 'string', 'required' => true]], 'files' => null]);

        $this->assertSame(2, $schema->getVersion());
    }
}
