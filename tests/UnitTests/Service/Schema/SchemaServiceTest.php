<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Schema;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\EventSystem\Schema\Event\SchemaAfterWriteEvent;
use App\EventSystem\Schema\Event\SchemaBeforeWriteEvent;
use App\Exception\Client400BadContentException;
use App\Exception\Client404NotFoundException;
use App\Exception\Client409ConflictException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Factory\Type\RedisKeyFactory;
use App\Service\ElementManager;
use App\Service\GraphStructureService;
use App\Service\Schema\BuiltInSchemaProvider;
use App\Service\Schema\SchemaService;
use App\Type\ElementKind;
use App\Type\Schema\SchemaDefinition;
use App\Type\Schema\SchemaMode;
use App\Type\Schema\SchemaRevisionAction;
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
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;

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
    /** @var ObjectProphecy<EventDispatcherInterface> */
    private ObjectProphecy $eventDispatcher;
    /** @var array<string, string> */
    private array $redisData = [];
    /** @var list<object> */
    private array $events = [];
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

    protected function setUp(): void
    {
        $this->client = $this->prophesize(ClientInterface::class);
        $this->elementManager = $this->prophesize(ElementManager::class);
        $this->redis = $this->prophesize(RedisClient::class);
        $this->graphStructureService = $this->prophesize(GraphStructureService::class);
        $this->eventDispatcher = $this->prophesize(EventDispatcherInterface::class);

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

            return $this;
        });
        $this->elementManager->flush()->will(function () use ($test) {
            ++$test->flushCount;

            return $this;
        });
        $this->elementManager->getElement(Argument::any())->will(function (array $args) use ($test) {
            foreach ($test->database as $definition) {
                if ($definition->getId()?->toString() === $args[0]->toString()) {
                    return $definition->toNodeElement()->addProperties(['created' => '2026-01-01T00:00:00+00:00']);
                }
            }

            return null;
        });

        $this->redis->get(Argument::type('string'))->will(function (array $args) use ($test) {
            return $test->redisData[$args[0]] ?? null;
        });
        $this->redis->set(Argument::type('string'), Argument::cetera())->will(function (array $args) use ($test) {
            if (!$test->redisLockIsFree) {
                return null;
            }
            $test->redisData[$args[0]] = $args[1];

            return 'OK';
        });
        $this->redis->setex(Argument::type('string'), Argument::any(), Argument::type('string'))->will(function (array $args) use ($test) {
            $test->redisData[$args[0]] = $args[2];

            return 'OK';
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

        $this->eventDispatcher->dispatch(Argument::any())->will(function (array $args) use ($test) {
            $test->events[] = $args[0];

            return $args[0];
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
            $this->redis->reveal(),
            new RedisKeyFactory(),
            new BuiltInSchemaProvider($configuration->reveal(), new Client400BadContentExceptionFactory($urlGenerator->reveal())),
            $this->graphStructureService->reveal(),
            $this->eventDispatcher->reveal(),
            new NullLogger(),
            new Client400BadContentExceptionFactory($urlGenerator->reveal()),
            new Client404NotFoundExceptionFactory($urlGenerator->reveal()),
            new Client409ConflictExceptionFactory($urlGenerator->reveal()),
            $lockWaitInMilliseconds,
        );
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
        return ['mode' => $mode, 'properties' => [$property => ['type' => 'string', 'required' => false, 'nullable' => false]], 'files' => null];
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
        $this->assertSame(1, $revision->getProperty('version'));
        $this->assertNull($revision->getProperty('_before'));
        $this->assertSame('partial', $revision->getProperty('_after')['mode']);
        $this->assertSame(['mode', 'files', 'rules', 'properties.title'], $revision->getProperty('changes'));
        $this->assertSame('HAS_REVISION', $relation->getType());
        $this->assertSame($node->getId()?->toString(), $relation->getStart()?->toString());
        $this->assertSame($revision->getId()?->toString(), $relation->getEnd()?->toString());
        $this->assertSame(1, $this->flushCount);
        $this->assertInstanceOf(SchemaBeforeWriteEvent::class, $this->events[0]);
        $this->assertInstanceOf(SchemaAfterWriteEvent::class, $this->events[1]);
        $this->assertNull($this->events[1]->getBefore());
        $this->assertSame(SchemaRevisionAction::UPDATE, $this->events[1]->getAction());
        $this->assertSame(['mode', 'files', 'rules', 'properties.title'], $this->events[1]->getChanges());
        $this->assertSame($schema, $this->events[1]->getAfter());
        $this->assertSame($schema->getId()?->toString(), $node->getId()?->toString());
    }

    public function testSavingAnExistingSchemaChangesTheStoredNode(): void
    {
        $stored = $this->store('Book', SchemaMode::PARTIAL, ['title' => ['type' => 'string', 'required' => false, 'nullable' => false]], version: 4);

        $schema = $this->createService()->save('Book', $this->definition(SchemaMode::STRICT, 'subtitle'));

        $this->assertSame(5, $schema->getVersion());
        $this->assertSame($stored->getId()?->toString(), $schema->getId()?->toString());
        $this->assertCount(1, $this->merged);
        $this->assertSame('2026-01-01T00:00:00+00:00', $this->merged[0]->getProperty('created'), 'the other properties of the node are kept');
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
        $this->assertSame([], $this->events);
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
        $this->createService()->save('User', ['mode' => SchemaMode::PARTIAL, 'properties' => ['email' => ['type' => 'string', 'required' => true, 'nullable' => false]], 'files' => null]);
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
        $this->store('User', SchemaMode::STRICT, ['nickname' => ['type' => 'string', 'required' => false, 'nullable' => false]]);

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
        $this->assertSame(7, $service->getStored('Book')?->getVersion(), 'answered from Redis');
        $service->forget('Book');
        $this->assertNull($service->getStored('Book'));
    }

    public function testBrokenCacheEntriesAreIgnored(): void
    {
        $this->store('Book');
        $this->redisData['schema:Book'] = 'not json';

        $this->assertSame('Book', $this->createService()->getStored('Book')?->getName());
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

        $this->assertSame(['Data', 'Schema', 'SchemaRevision', 'HAS_REVISION'], array_map(static fn (NodeElementInterface $node): mixed => $node->getProperty('name'), $this->createdNodes('Schema')));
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

        $this->assertSame(['Data'], array_map(static fn (NodeElementInterface $node): mixed => $node->getProperty('name'), $this->createdNodes('Schema')));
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
        $this->assertSame(10, $builtInCount);
        $this->assertSame(['Data', 'RELATED', 'OWNS'], $progress);
        $this->assertSame(['created' => 13, 'updated' => 0, 'unchanged' => 0], $result);
        $this->assertSame(ElementKind::RELATION, $this->database['OWNS']->getKind());
        $this->assertSame(ElementKind::NODE, $this->database['Data']->getKind());
    }

    public function testSyncRepairsStoredBuiltInSchemasAndKeepsExtensions(): void
    {
        $this->nodeTypes = ['User'];
        $service = $this->createService();
        $service->sync();
        $user = $this->database['User'];
        $this->database['User'] = $user->withDefinition(SchemaMode::AUTO, ['nickname' => ['type' => 'string', 'required' => false, 'nullable' => false]], ['maxSize' => 5]);
        $service->forget('User');
        $this->created = [];

        $result = $service->sync();

        $this->assertSame(1, $result['updated']);
        $this->assertSame(9, $result['unchanged']);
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

        $result = $service->sync();

        $this->assertSame(['created' => 0, 'updated' => 0, 'unchanged' => 10], $result);
        $this->assertSame([], $this->created);
        $this->assertSame([], $this->merged);
    }
}
