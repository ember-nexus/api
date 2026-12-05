<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\SearchStep\EventListener;

use App\EventSystem\SearchStep\Event\SearchStepEvent;
use App\EventSystem\SearchStep\EventListener\ElasticsearchQueryDslMixinSearchStepEventListener;
use App\Exception\Client400BadContentException;
use App\Exception\Server500InternalServerErrorException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Server500InternalServerErrorExceptionFactory;
use App\Security\AccessChecker;
use App\Security\AuthProvider;
use App\Service\CapabilityReadAccessService;
use App\Service\ExpressionService;
use App\Service\GraphStructureService;
use App\Service\Search\ElasticsearchForbiddenFeatureCheckService;
use App\Service\Search\ElasticsearchQueryDefinitionService;
use App\Type\SearchStepType;
use App\Type\Uuid;
use Beste\Psr\Log\TestLogger;
use Elastic\Elasticsearch\Client;
use Elastic\Elasticsearch\ClientBuilder;
use Elastic\Elasticsearch\Response\Elasticsearch;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Http\Client\HttpAsyncClient;
use Http\Promise\FulfilledPromise;
use Http\Promise\Promise;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Psr\Http\Message\RequestInterface;
use ReflectionMethod;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Syndesi\ElasticEntityManager\Type\EntityManager as ElasticEntityManager;

/**
 * @SuppressWarnings(PHPMD.ExcessiveClassLength)
 */
#[Small]
#[CoversClass(ElasticsearchQueryDslMixinSearchStepEventListener::class)]
#[AllowMockObjectsWithoutExpectations]
class ElasticsearchQueryDslMixinSearchStepEventListenerTest extends TestCase
{
    use ProphecyTrait;

    public function buildElasticsearchQueryDslMixinSearchStepEventListener(
        ?AuthProvider $authProvider = null,
        ?AccessChecker $accessChecker = null,
        ?ElasticEntityManager $elasticEntityManager = null,
        ?ExpressionService $expressionService = null,
        ?GraphStructureService $graphStructureService = null,
        ?ElasticsearchQueryDefinitionService $elasticsearchQueryDefinitionService = null,
        ?Client400BadContentExceptionFactory $client400BadContentExceptionFactory = null,
        ?Server500InternalServerErrorExceptionFactory $server500InternalServerErrorExceptionFactory = null,
        ?CapabilityReadAccessService $capabilityReadAccessService = null,
    ): ElasticsearchQueryDslMixinSearchStepEventListener {
        $authProvider = $authProvider ?? $this->prophesize(AuthProvider::class)->reveal();
        $accessChecker = $accessChecker ?? $this->prophesize(AccessChecker::class)->reveal();
        $elasticEntityManager = $elasticEntityManager ?? $this->prophesize(ElasticEntityManager::class)->reveal();
        $expressionService = $expressionService ?? $this->prophesize(ExpressionService::class)->reveal();
        $graphStructureService = $graphStructureService ?? $this->prophesize(GraphStructureService::class)->reveal();
        $client400BadContentExceptionFactory = $client400BadContentExceptionFactory ?? $this->prophesize(Client400BadContentExceptionFactory::class)->reveal();
        $elasticsearchQueryDefinitionService = $elasticsearchQueryDefinitionService ?? new ElasticsearchQueryDefinitionService(
            new ElasticsearchForbiddenFeatureCheckService($client400BadContentExceptionFactory),
            $client400BadContentExceptionFactory
        );
        $server500InternalServerErrorExceptionFactory = $server500InternalServerErrorExceptionFactory ?? $this->prophesize(Server500InternalServerErrorExceptionFactory::class)->reveal();

        return new ElasticsearchQueryDslMixinSearchStepEventListener(
            $authProvider,
            $accessChecker,
            $elasticEntityManager,
            $expressionService,
            $graphStructureService,
            $elasticsearchQueryDefinitionService,
            $capabilityReadAccessService ?? $this->buildCapabilityReadAccessService([]),
            $client400BadContentExceptionFactory,
            $server500InternalServerErrorExceptionFactory
        );
    }

    /**
     * @param list<string> $labels
     */
    private function buildCapabilityReadAccessService(array $labels): CapabilityReadAccessService
    {
        $service = $this->prophesize(CapabilityReadAccessService::class);
        $service->getReadableLabels(Argument::any())->willReturn($labels);

        return $service->reveal();
    }

    public function testGetIndicesReturnsStarIfNoIndicesAreDefined(): void
    {
        $elasticsearchQueryDslMixinSearchStepEventListener = $this->buildElasticsearchQueryDslMixinSearchStepEventListener();
        $method = new ReflectionMethod(ElasticsearchQueryDslMixinSearchStepEventListener::class, 'getIndices');

        $event = new SearchStepEvent(
            SearchStepType::ELASTICSEARCH_QUERY_DSL_MIXIN,
            [],
            []
        );

        $result = $method->invokeArgs($elasticsearchQueryDslMixinSearchStepEventListener, [$event]);

        $this->assertSame('*', $result);
    }

    public function testGetIndicesReturnsIndicesStringWhenProvidedWithIndices(): void
    {
        $graphStructureService = $this->createMock(GraphStructureService::class);
        $graphStructureService
            ->method('getTypeFromElasticIndex')
            ->willReturnCallback(static function (string $index): string {
                return match ($index) {
                    'node_data' => 'Data',
                    'node_taxon' => 'Taxon',
                    'node_plant' => 'Plant',
                    'relation_is_member_of' => 'IS_MEMBER_OF',
                    'relation_has_tag' => 'HAS_TAG',
                    'relation_owns' => 'OWNS',
                    default => throw new InvalidArgumentException(sprintf('Unexpected index: %s', $index)),
                };
            });
        $elasticsearchQueryDslMixinSearchStepEventListener = $this->buildElasticsearchQueryDslMixinSearchStepEventListener(
            graphStructureService: $graphStructureService
        );
        $method = new ReflectionMethod(ElasticsearchQueryDslMixinSearchStepEventListener::class, 'getIndices');

        $event = new SearchStepEvent(
            SearchStepType::ELASTICSEARCH_QUERY_DSL_MIXIN,
            [],
            [
                'nodeTypes' => ['Data', 'Taxon', 'Plant'],
                'relationTypes' => ['IS_MEMBER_OF', 'HAS_TAG', 'OWNS'],
            ]
        );

        $result = $method->invokeArgs($elasticsearchQueryDslMixinSearchStepEventListener, [$event]);

        $this->assertSame('node_data,node_plant,node_taxon,relation_has_tag,relation_is_member_of,relation_owns', $result);
    }

    public function testGetIndicesFailsWhenNodeTypesIsNotArray(): void
    {
        /** @var ObjectProphecy<UrlGeneratorInterface> $urlGenerator */
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator
            ->generate(
                Argument::is('exception-detail'),
                Argument::is(['code' => '400', 'name' => 'bad-content']),
                Argument::is(UrlGeneratorInterface::ABSOLUTE_URL)
            )
            ->shouldBeCalledOnce()
            ->willReturn('https://mock.dev/123');
        $urlGenerator = $urlGenerator->reveal();
        $client400BadContentExceptionFactory = new Client400BadContentExceptionFactory($urlGenerator);

        $elasticsearchQueryDslMixinSearchStepEventListener = $this->buildElasticsearchQueryDslMixinSearchStepEventListener(
            client400BadContentExceptionFactory: $client400BadContentExceptionFactory
        );

        $method = new ReflectionMethod(ElasticsearchQueryDslMixinSearchStepEventListener::class, 'getIndices');

        $event = new SearchStepEvent(
            SearchStepType::ELASTICSEARCH_QUERY_DSL_MIXIN,
            [],
            [
                'nodeTypes' => 'something else',
            ]
        );

        try {
            $method->invokeArgs($elasticsearchQueryDslMixinSearchStepEventListener, [$event]);
            $this->fail('Expected exception to be thrown.');
        } catch (Client400BadContentException $exception) {
            $this->assertSame("Endpoint expects property 'nodeTypes' to be array, got string 'something else'.", $exception->getDetail());
        }
    }

    public function testGetIndicesFailsWhenRelationTypesIsNotArray(): void
    {
        /** @var ObjectProphecy<UrlGeneratorInterface> $urlGenerator */
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator
            ->generate(
                Argument::is('exception-detail'),
                Argument::is(['code' => '400', 'name' => 'bad-content']),
                Argument::is(UrlGeneratorInterface::ABSOLUTE_URL)
            )
            ->shouldBeCalledOnce()
            ->willReturn('https://mock.dev/123');
        $urlGenerator = $urlGenerator->reveal();
        $client400BadContentExceptionFactory = new Client400BadContentExceptionFactory($urlGenerator);

        $elasticsearchQueryDslMixinSearchStepEventListener = $this->buildElasticsearchQueryDslMixinSearchStepEventListener(
            client400BadContentExceptionFactory: $client400BadContentExceptionFactory
        );

        $method = new ReflectionMethod(ElasticsearchQueryDslMixinSearchStepEventListener::class, 'getIndices');

        $event = new SearchStepEvent(
            SearchStepType::ELASTICSEARCH_QUERY_DSL_MIXIN,
            [],
            [
                'relationTypes' => 'something else',
            ]
        );

        try {
            $method->invokeArgs($elasticsearchQueryDslMixinSearchStepEventListener, [$event]);
            $this->fail('Expected exception to be thrown.');
        } catch (Client400BadContentException $exception) {
            $this->assertSame("Endpoint expects property 'relationTypes' to be array, got string 'something else'.", $exception->getDetail());
        }
    }

    public function testExecuteExpressionsInQueryIgnoresNormalStrings(): void
    {
        $elasticsearchQueryDslMixinSearchStepEventListener = $this->buildElasticsearchQueryDslMixinSearchStepEventListener();
        $method = new ReflectionMethod(ElasticsearchQueryDslMixinSearchStepEventListener::class, 'executeExpressionsInQuery');

        $originalArray = [
            'key' => 'value',
            'nested' => [
                'otherKey' => 'other value',
                'prefixMatch' => '{{something else',
                'suffixMatch' => 'something else}}',
            ],
        ];
        $executedArray = $originalArray;
        $parameters = [];

        $method->invokeArgs($elasticsearchQueryDslMixinSearchStepEventListener, [&$executedArray, $parameters]);

        $this->assertEquals($originalArray, $executedArray);
    }

    public function testExecuteExpressionsInQueryExecutesExpressionsProperly(): void
    {
        $originalArray = [
            'key' => '{{"some expression"}}',
        ];
        $executedArray = $originalArray;
        $parameters = ['a' => 'b'];

        $expressionService = $this->prophesize(ExpressionService::class);
        $expressionService
            ->runExpression(Argument::is('"some expression"'), Argument::is($parameters))
            ->shouldBeCalledOnce()
            ->willReturn('result');

        $elasticsearchQueryDslMixinSearchStepEventListener = $this->buildElasticsearchQueryDslMixinSearchStepEventListener(
            expressionService: $expressionService->reveal()
        );
        $method = new ReflectionMethod(ElasticsearchQueryDslMixinSearchStepEventListener::class, 'executeExpressionsInQuery');

        $method->invokeArgs($elasticsearchQueryDslMixinSearchStepEventListener, [&$executedArray, $parameters]);

        $this->assertNotEquals($originalArray, $executedArray);
        $this->assertSame('result', $executedArray['key']);
    }

    public function testFormatElementResults(): void
    {
        $response = $this->prophesize(Elasticsearch::class);
        $response
            ->asArray()
            ->shouldBeCalledOnce()
            ->willReturn([
                'hits' => [
                    'hits' => [
                        [
                            '_id' => '02IiNr0G8viOVKk13GkWf89F0kIugSLErQnjs',
                            '_index' => 'node_data',
                            '_score' => 2.1,
                        ],
                        [
                            '_id' => '02IiNr0G8viOVKjRENlzl7fDQix8mdM4oc3jJ',
                            '_index' => 'node_plant',
                            '_score' => 1.7,
                        ],
                        [
                            '_id' => '02IiNr0G8viOVKlAONYTlKBUu91I1UGyO84Hw',
                            '_index' => 'relation_owns',
                            '_score' => 0.3,
                        ],
                    ],
                ],
            ]);

        $graphStructureService = $this->prophesize(GraphStructureService::class);
        $graphStructureService
            ->getTypeFromElasticIndex('node_data')
            ->shouldBeCalledOnce()
            ->willReturn('Data');
        $graphStructureService
            ->getTypeFromElasticIndex('node_plant')
            ->shouldBeCalledOnce()
            ->willReturn('Plant');
        $graphStructureService
            ->getTypeFromElasticIndex('relation_owns')
            ->shouldBeCalledOnce()
            ->willReturn('OWNS');

        $elasticsearchQueryDslMixinSearchStepEventListener = $this->buildElasticsearchQueryDslMixinSearchStepEventListener(
            graphStructureService: $graphStructureService->reveal()
        );
        $method = new ReflectionMethod(ElasticsearchQueryDslMixinSearchStepEventListener::class, 'formatElementResults');

        $result = $method->invokeArgs($elasticsearchQueryDslMixinSearchStepEventListener, [$response->reveal()]);

        $this->assertCount(3, $result);
        $this->assertSame('02IiNr0G8viOVKk13GkWf89F0kIugSLErQnjs', (string) $result[0]['id']);
        $this->assertSame('02IiNr0G8viOVKjRENlzl7fDQix8mdM4oc3jJ', (string) $result[1]['id']);
        $this->assertSame('02IiNr0G8viOVKlAONYTlKBUu91I1UGyO84Hw', (string) $result[2]['id']);
        $this->assertSame('Data', $result[0]['type']);
        $this->assertSame('Plant', $result[1]['type']);
        $this->assertSame('OWNS', $result[2]['type']);
        $this->assertSame(2.1, $result[0]['metadata']['score']);
        $this->assertSame(1.7, $result[1]['metadata']['score']);
        $this->assertSame(0.3, $result[2]['metadata']['score']);
    }

    public function testFormatElementResultsAddsHighlightAndSortToMetadataOnlyWhenReturnedByElasticsearch(): void
    {
        $response = $this->prophesize(Elasticsearch::class);
        $response
            ->asArray()
            ->shouldBeCalledOnce()
            ->willReturn([
                'hits' => [
                    'hits' => [
                        [
                            '_id' => '02IiNr0G8viOVKk13GkWf89F0kIugSLErQnjs',
                            '_index' => 'node_plant',
                            '_score' => 2.1,
                            'highlight' => ['name' => ['Flame <em>Lily</em>']],
                            'sort' => ['Flame Lily'],
                            'matched_queries' => ['embedding' => 0.93],
                        ],
                        [
                            '_id' => '02IiNr0G8viOVKjRENlzl7fDQix8mdM4oc3jJ',
                            '_index' => 'node_plant',
                            '_score' => 1.7,
                        ],
                    ],
                ],
            ]);
        $graphStructureService = $this->prophesize(GraphStructureService::class);
        $graphStructureService->getTypeFromElasticIndex('node_plant')->willReturn('Plant');

        $listener = $this->buildElasticsearchQueryDslMixinSearchStepEventListener(
            graphStructureService: $graphStructureService->reveal()
        );
        $method = new ReflectionMethod(ElasticsearchQueryDslMixinSearchStepEventListener::class, 'formatElementResults');

        $result = $method->invokeArgs($listener, [$response->reveal()]);

        $this->assertSame(
            ['score' => 2.1, 'highlight' => ['name' => ['Flame <em>Lily</em>']], 'sort' => ['Flame Lily'], 'matchedQueries' => ['embedding' => 0.93]],
            $result[0]['metadata']
        );
        $this->assertSame(['score' => 1.7], $result[1]['metadata']);
    }

    public function testGetElementMetadataIsIndexedByElementId(): void
    {
        $listener = $this->buildElasticsearchQueryDslMixinSearchStepEventListener();
        $method = new ReflectionMethod(ElasticsearchQueryDslMixinSearchStepEventListener::class, 'getElementMetadata');

        $result = $method->invokeArgs($listener, [[
            ['id' => Uuid::fromString('02IiNr0G8viOVKk13GkWf89F0kIugSLErQnjs'), 'type' => 'Plant', 'metadata' => ['score' => 2.1, 'highlight' => ['name' => ['x']]]],
            ['id' => Uuid::fromString('02IiNr0G8viOVKjRENlzl7fDQix8mdM4oc3jJ'), 'type' => 'Plant', 'metadata' => ['score' => 1.7]],
        ]]);

        $this->assertSame(
            [
                '02IiNr0G8viOVKk13GkWf89F0kIugSLErQnjs' => ['score' => 2.1, 'highlight' => ['name' => ['x']]],
                '02IiNr0G8viOVKjRENlzl7fDQix8mdM4oc3jJ' => ['score' => 1.7],
            ],
            $result
        );
    }

    public function testGetQueryFromEventReturnsQueryOfTypeArray(): void
    {
        $elasticsearchQueryDslMixinSearchStepEventListener = $this->buildElasticsearchQueryDslMixinSearchStepEventListener();
        $method = new ReflectionMethod(ElasticsearchQueryDslMixinSearchStepEventListener::class, 'getQueryFromEvent');

        $query = [
            'key' => 'value',
        ];
        $event = new SearchStepEvent(
            SearchStepType::ELASTICSEARCH_QUERY_DSL_MIXIN,
            $query,
            []
        );

        $result = $method->invokeArgs($elasticsearchQueryDslMixinSearchStepEventListener, [$event]);

        $this->assertEquals($query, $result);
    }

    public function testGetQueryFromEventFailsOnNullQuery(): void
    {
        /** @var ObjectProphecy<UrlGeneratorInterface> $urlGenerator */
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator
            ->generate(
                Argument::is('exception-detail'),
                Argument::is(['code' => '400', 'name' => 'bad-content']),
                Argument::is(UrlGeneratorInterface::ABSOLUTE_URL)
            )
            ->shouldBeCalledOnce()
            ->willReturn('https://mock.dev/123');
        $urlGenerator = $urlGenerator->reveal();
        $client400BadContentExceptionFactory = new Client400BadContentExceptionFactory($urlGenerator);

        $elasticsearchQueryDslMixinSearchStepEventListener = $this->buildElasticsearchQueryDslMixinSearchStepEventListener(
            client400BadContentExceptionFactory: $client400BadContentExceptionFactory
        );
        $method = new ReflectionMethod(ElasticsearchQueryDslMixinSearchStepEventListener::class, 'getQueryFromEvent');

        $event = new SearchStepEvent(
            SearchStepType::ELASTICSEARCH_QUERY_DSL_MIXIN,
            null,
            []
        );

        try {
            $method->invokeArgs($elasticsearchQueryDslMixinSearchStepEventListener, [$event]);
            $this->fail('Expected exception to be thrown.');
        } catch (Client400BadContentException $exception) {
            $this->assertSame("Endpoint expects property 'query' to be array, got null.", $exception->getDetail());
        }
    }

    public function testGetQueryFromEventFailsOnStringQuery(): void
    {
        /** @var ObjectProphecy<UrlGeneratorInterface> $urlGenerator */
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator
            ->generate(
                Argument::is('exception-detail'),
                Argument::is(['code' => '400', 'name' => 'bad-content']),
                Argument::is(UrlGeneratorInterface::ABSOLUTE_URL)
            )
            ->shouldBeCalledOnce()
            ->willReturn('https://mock.dev/123');
        $urlGenerator = $urlGenerator->reveal();
        $client400BadContentExceptionFactory = new Client400BadContentExceptionFactory($urlGenerator);

        $elasticsearchQueryDslMixinSearchStepEventListener = $this->buildElasticsearchQueryDslMixinSearchStepEventListener(
            client400BadContentExceptionFactory: $client400BadContentExceptionFactory
        );
        $method = new ReflectionMethod(ElasticsearchQueryDslMixinSearchStepEventListener::class, 'getQueryFromEvent');

        $event = new SearchStepEvent(
            SearchStepType::ELASTICSEARCH_QUERY_DSL_MIXIN,
            'some string query',
            []
        );

        try {
            $method->invokeArgs($elasticsearchQueryDslMixinSearchStepEventListener, [$event]);
            $this->fail('Expected exception to be thrown.');
        } catch (Client400BadContentException $exception) {
            $this->assertSame("Endpoint expects property 'query' to be array, got string 'some string query'.", $exception->getDetail());
        }
    }

    public function testGetPageFromParametersReturnsDefaultValueIfNoParameterIsSet(): void
    {
        $elasticsearchQueryDslMixinSearchStepEventListener = $this->buildElasticsearchQueryDslMixinSearchStepEventListener();
        $method = new ReflectionMethod(ElasticsearchQueryDslMixinSearchStepEventListener::class, 'getPageFromParameters');

        $parameters = [];
        $result = $method->invokeArgs($elasticsearchQueryDslMixinSearchStepEventListener, [$parameters]);

        $this->assertEquals(1, $result);
    }

    public function testGetPageFromParametersReturnsParameterIfSet(): void
    {
        $elasticsearchQueryDslMixinSearchStepEventListener = $this->buildElasticsearchQueryDslMixinSearchStepEventListener();
        $method = new ReflectionMethod(ElasticsearchQueryDslMixinSearchStepEventListener::class, 'getPageFromParameters');

        $parameters = [
            'page' => 1234,
        ];
        $result = $method->invokeArgs($elasticsearchQueryDslMixinSearchStepEventListener, [$parameters]);

        $this->assertEquals(1234, $result);
    }

    public function testGetPageFromParametersFailsIfPageParameterIsNotOfTypeInt(): void
    {
        /** @var ObjectProphecy<UrlGeneratorInterface> $urlGenerator */
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator
            ->generate(
                Argument::is('exception-detail'),
                Argument::is(['code' => '400', 'name' => 'bad-content']),
                Argument::is(UrlGeneratorInterface::ABSOLUTE_URL)
            )
            ->shouldBeCalledOnce()
            ->willReturn('https://mock.dev/123');
        $urlGenerator = $urlGenerator->reveal();
        $client400BadContentExceptionFactory = new Client400BadContentExceptionFactory($urlGenerator);

        $elasticsearchQueryDslMixinSearchStepEventListener = $this->buildElasticsearchQueryDslMixinSearchStepEventListener(
            client400BadContentExceptionFactory: $client400BadContentExceptionFactory
        );
        $method = new ReflectionMethod(ElasticsearchQueryDslMixinSearchStepEventListener::class, 'getPageFromParameters');

        $parameters = [
            'page' => 'something else',
        ];

        try {
            $method->invokeArgs($elasticsearchQueryDslMixinSearchStepEventListener, [$parameters]);
            $this->fail('Expected exception to be thrown.');
        } catch (Client400BadContentException $exception) {
            $this->assertSame("Endpoint expects property 'page' to be integer, got string 'something else'.", $exception->getDetail());
        }
    }

    public function testGetPageSizeFromParametersReturnsDefaultValueIfNoParameterIsSet(): void
    {
        $elasticsearchQueryDslMixinSearchStepEventListener = $this->buildElasticsearchQueryDslMixinSearchStepEventListener();
        $method = new ReflectionMethod(ElasticsearchQueryDslMixinSearchStepEventListener::class, 'getPageSizeFromParameters');

        $parameters = [];
        $result = $method->invokeArgs($elasticsearchQueryDslMixinSearchStepEventListener, [$parameters]);

        $this->assertEquals(25, $result);
    }

    public function testGetPageSizeFromParametersReturnsParameterIfSet(): void
    {
        $elasticsearchQueryDslMixinSearchStepEventListener = $this->buildElasticsearchQueryDslMixinSearchStepEventListener();
        $method = new ReflectionMethod(ElasticsearchQueryDslMixinSearchStepEventListener::class, 'getPageSizeFromParameters');

        $parameters = [
            'pageSize' => 100,
        ];
        $result = $method->invokeArgs($elasticsearchQueryDslMixinSearchStepEventListener, [$parameters]);

        $this->assertEquals(100, $result);
    }

    public function testGetPageSizeFromParametersFailsIfPageParameterIsNotOfTypeInt(): void
    {
        /** @var ObjectProphecy<UrlGeneratorInterface> $urlGenerator */
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator
            ->generate(
                Argument::is('exception-detail'),
                Argument::is(['code' => '400', 'name' => 'bad-content']),
                Argument::is(UrlGeneratorInterface::ABSOLUTE_URL)
            )
            ->shouldBeCalledOnce()
            ->willReturn('https://mock.dev/123');
        $urlGenerator = $urlGenerator->reveal();
        $client400BadContentExceptionFactory = new Client400BadContentExceptionFactory($urlGenerator);

        $elasticsearchQueryDslMixinSearchStepEventListener = $this->buildElasticsearchQueryDslMixinSearchStepEventListener(
            client400BadContentExceptionFactory: $client400BadContentExceptionFactory
        );
        $method = new ReflectionMethod(ElasticsearchQueryDslMixinSearchStepEventListener::class, 'getPageSizeFromParameters');

        $parameters = [
            'pageSize' => 'something else',
        ];

        try {
            $method->invokeArgs($elasticsearchQueryDslMixinSearchStepEventListener, [$parameters]);
            $this->fail('Expected exception to be thrown.');
        } catch (Client400BadContentException $exception) {
            $this->assertSame("Endpoint expects property 'pageSize' to be integer, got string 'something else'.", $exception->getDetail());
        }
    }

    public function testGetMinScoreFromParametersReturnsDefaultValueIfNoParameterIsSet(): void
    {
        $elasticsearchQueryDslMixinSearchStepEventListener = $this->buildElasticsearchQueryDslMixinSearchStepEventListener();
        $method = new ReflectionMethod(ElasticsearchQueryDslMixinSearchStepEventListener::class, 'getMinScoreFromParameters');

        $parameters = [];
        $result = $method->invokeArgs($elasticsearchQueryDslMixinSearchStepEventListener, [$parameters]);

        $this->assertNull($result);
    }

    public function testGetMinScoreFromParametersReturnsParameterIfSetToInt(): void
    {
        $elasticsearchQueryDslMixinSearchStepEventListener = $this->buildElasticsearchQueryDslMixinSearchStepEventListener();
        $method = new ReflectionMethod(ElasticsearchQueryDslMixinSearchStepEventListener::class, 'getMinScoreFromParameters');

        $parameters = [
            'minScore' => 10,
        ];
        $result = $method->invokeArgs($elasticsearchQueryDslMixinSearchStepEventListener, [$parameters]);

        $this->assertEquals(10, $result);
    }

    public function testGetMinScoreFromParametersReturnsParameterIfSetToFloat(): void
    {
        $elasticsearchQueryDslMixinSearchStepEventListener = $this->buildElasticsearchQueryDslMixinSearchStepEventListener();
        $method = new ReflectionMethod(ElasticsearchQueryDslMixinSearchStepEventListener::class, 'getMinScoreFromParameters');

        $parameters = [
            'minScore' => 0.23,
        ];
        $result = $method->invokeArgs($elasticsearchQueryDslMixinSearchStepEventListener, [$parameters]);

        $this->assertEquals(0.23, $result);
    }

    public function testGetMinScoreFromParametersFailsIfPageParameterIsNotOfTypeNumeric(): void
    {
        /** @var ObjectProphecy<UrlGeneratorInterface> $urlGenerator */
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator
            ->generate(
                Argument::is('exception-detail'),
                Argument::is(['code' => '400', 'name' => 'bad-content']),
                Argument::is(UrlGeneratorInterface::ABSOLUTE_URL)
            )
            ->shouldBeCalledOnce()
            ->willReturn('https://mock.dev/123');
        $urlGenerator = $urlGenerator->reveal();
        $client400BadContentExceptionFactory = new Client400BadContentExceptionFactory($urlGenerator);

        $elasticsearchQueryDslMixinSearchStepEventListener = $this->buildElasticsearchQueryDslMixinSearchStepEventListener(
            client400BadContentExceptionFactory: $client400BadContentExceptionFactory
        );
        $method = new ReflectionMethod(ElasticsearchQueryDslMixinSearchStepEventListener::class, 'getMinScoreFromParameters');

        $parameters = [
            'minScore' => 'something else',
        ];

        try {
            $method->invokeArgs($elasticsearchQueryDslMixinSearchStepEventListener, [$parameters]);
            $this->fail('Expected exception to be thrown.');
        } catch (Client400BadContentException $exception) {
            $this->assertSame("Endpoint expects property 'minScore' to be integer|float, got string 'something else'.", $exception->getDetail());
        }
    }

    public function testBuildCombinedQueryBuildsCorrectQuery(): void
    {
        $userId = Uuid::fromString('02IiNr0G8viOVKkeeEiCB89pEDlc8Mwl2SaCa');

        $authProvider = $this->prophesize(AuthProvider::class);
        $authProvider
            ->getUserId()
            ->shouldBeCalledOnce()
            ->willReturn($userId);

        $accessChecker = $this->prophesize(AccessChecker::class);
        $accessChecker
            ->getUsersGroups(Argument::is($userId))
            ->shouldBeCalledOnce()
            ->willReturn([Uuid::fromString('02IiNr0G8viOVKk5A1oUrobeqiMg7ie7bN5Un')]);

        $elasticsearchQueryDslMixinSearchStepEventListener = $this->buildElasticsearchQueryDslMixinSearchStepEventListener(
            authProvider: $authProvider->reveal(),
            accessChecker: $accessChecker->reveal()
        );
        $method = new ReflectionMethod(ElasticsearchQueryDslMixinSearchStepEventListener::class, 'buildCombinedQuery');

        $event = new SearchStepEvent(
            SearchStepType::ELASTICSEARCH_QUERY_DSL_MIXIN,
            [
                'match' => [
                    'description' => [
                        'query' => 'lily',
                    ],
                ],
            ],
            []
        );

        $result = $method->invokeArgs($elasticsearchQueryDslMixinSearchStepEventListener, [$event]);

        $this->assertEquals(
            [
                '_source' => [
                    '_id',
                ],
                'from' => 0,
                'size' => 25,
                'query' => [
                    'bool' => [
                        'must' => [
                            [
                                'match' => [
                                    'description' => [
                                        'query' => 'lily',
                                    ],
                                ],
                            ],
                        ],
                        'filter' => [
                            [
                                'bool' => [
                                    'should' => [
                                        [
                                            'terms' => [
                                                '_groupsWithSearchAccess.keyword' => [
                                                    '02IiNr0G8viOVKk5A1oUrobeqiMg7ie7bN5Un',
                                                ],
                                            ],
                                        ],
                                        [
                                            'term' => [
                                                '_usersWithSearchAccess.keyword' => [
                                                    'value' => '02IiNr0G8viOVKkeeEiCB89pEDlc8Mwl2SaCa',
                                                ],
                                            ],
                                        ],
                                    ],
                                    'minimum_should_match' => 1,
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            $result
        );
    }

    public function testBuildCombinedQueryBuildsCorrectQueryWithMinScore(): void
    {
        $userId = Uuid::fromString('02IiNr0G8viOVKjvoi8uqVk7e2PPx3w4acLGo');

        $authProvider = $this->prophesize(AuthProvider::class);
        $authProvider
            ->getUserId()
            ->shouldBeCalledOnce()
            ->willReturn($userId);

        $accessChecker = $this->prophesize(AccessChecker::class);
        $accessChecker
            ->getUsersGroups(Argument::is($userId))
            ->shouldBeCalledOnce()
            ->willReturn([Uuid::fromString('02IiNr0G8viOVKjkNGqIODszlFHq6FLRnkDB1')]);

        $elasticsearchQueryDslMixinSearchStepEventListener = $this->buildElasticsearchQueryDslMixinSearchStepEventListener(
            authProvider: $authProvider->reveal(),
            accessChecker: $accessChecker->reveal()
        );
        $method = new ReflectionMethod(ElasticsearchQueryDslMixinSearchStepEventListener::class, 'buildCombinedQuery');

        $event = new SearchStepEvent(
            SearchStepType::ELASTICSEARCH_QUERY_DSL_MIXIN,
            [
                'match' => [
                    'description' => [
                        'query' => 'lily',
                    ],
                ],
            ],
            [
                'minScore' => 0.75,
            ]
        );

        $result = $method->invokeArgs($elasticsearchQueryDslMixinSearchStepEventListener, [$event]);

        $this->assertEquals(
            [
                '_source' => [
                    '_id',
                ],
                'from' => 0,
                'size' => 25,
                'min_score' => 0.75,
                'query' => [
                    'bool' => [
                        'must' => [
                            [
                                'match' => [
                                    'description' => [
                                        'query' => 'lily',
                                    ],
                                ],
                            ],
                        ],
                        'filter' => [
                            [
                                'bool' => [
                                    'should' => [
                                        [
                                            'terms' => [
                                                '_groupsWithSearchAccess.keyword' => [
                                                    '02IiNr0G8viOVKjkNGqIODszlFHq6FLRnkDB1',
                                                ],
                                            ],
                                        ],
                                        [
                                            'term' => [
                                                '_usersWithSearchAccess.keyword' => [
                                                    'value' => '02IiNr0G8viOVKjvoi8uqVk7e2PPx3w4acLGo',
                                                ],
                                            ],
                                        ],
                                    ],
                                    'minimum_should_match' => 1,
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            $result
        );
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array<string, mixed>
     */
    private function buildCombinedQueryFor(array $query, array $capabilityLabels = []): array
    {
        $userId = Uuid::fromString('02IiNr0G8viOVKkeeEiCB89pEDlc8Mwl2SaCa');
        $authProvider = $this->prophesize(AuthProvider::class);
        $authProvider->getUserId()->willReturn($userId);
        $accessChecker = $this->prophesize(AccessChecker::class);
        $accessChecker->getUsersGroups(Argument::is($userId))->willReturn([]);

        $listener = $this->buildElasticsearchQueryDslMixinSearchStepEventListener(
            authProvider: $authProvider->reveal(),
            accessChecker: $accessChecker->reveal(),
            capabilityReadAccessService: $this->buildCapabilityReadAccessService($capabilityLabels)
        );
        $method = new ReflectionMethod(ElasticsearchQueryDslMixinSearchStepEventListener::class, 'buildCombinedQuery');
        $event = new SearchStepEvent(SearchStepType::ELASTICSEARCH_QUERY_DSL_MIXIN, $query, []);

        /** @var array<string, mixed> $result */
        $result = $method->invokeArgs($listener, [$event]);
        $this->lastEvent = $event;

        return $result;
    }

    private ?SearchStepEvent $lastEvent = null;

    public function testNodesOfACapabilityAreMatchedByTheirIndexInsteadOfThePrecomputedAccess(): void
    {
        $without = $this->buildCombinedQueryFor(['match' => ['name' => 'lily']]);
        $with = $this->buildCombinedQueryFor(['match' => ['name' => 'lily']], ['User', 'Group']);

        $this->assertCount(2, $without['query']['bool']['filter'][0]['bool']['should']);
        $this->assertSame(
            [['term' => ['_index' => 'node_user']], ['term' => ['_index' => 'node_group']]],
            array_slice($with['query']['bool']['filter'][0]['bool']['should'], 2)
        );
        $this->assertSame(1, $with['query']['bool']['filter'][0]['bool']['minimum_should_match']);
    }

    public function testBuildCombinedQueryWithShorthandQueryHasNoHighlightAndNoSort(): void
    {
        $result = $this->buildCombinedQueryFor(['match' => ['name' => 'lily']]);

        $this->assertSame(['match' => ['name' => 'lily']], $result['query']['bool']['must'][0]);
        $this->assertArrayNotHasKey('highlight', $result);
        $this->assertArrayNotHasKey('sort', $result);
        $this->assertArrayNotHasKey('track_scores', $result);
    }

    public function testBuildCombinedQueryWithExtendedQueryUsesTheInnerQueryAndResolvesItForDiagnostics(): void
    {
        $result = $this->buildCombinedQueryFor(['query' => ['match' => ['name' => 'lily']]]);

        $this->assertSame(['match' => ['name' => 'lily']], $result['query']['bool']['must'][0]);
        $this->assertSame(['match' => ['name' => 'lily']], $this->lastEvent?->getResolvedQuery());
    }

    public function testBuildCombinedQueryAddsHighlight(): void
    {
        $result = $this->buildCombinedQueryFor([
            'query' => ['match' => ['name' => 'lily']],
            'highlight' => ['fields' => ['name' => []]],
        ]);

        $this->assertArrayHasKey('highlight', $result);
        $this->assertSame(['name'], array_keys($result['highlight']['fields']));
        $this->assertArrayNotHasKey('sort', $result);
        $this->assertArrayNotHasKey('track_scores', $result);
        // access restrictions stay in place, in filter context
        $this->assertCount(1, $result['query']['bool']['must']);
        $this->assertCount(1, $result['query']['bool']['filter']);
        $this->assertSame(['_id'], $result['_source']);
    }

    public function testBuildCombinedQueryAddsSortAndTracksScores(): void
    {
        $result = $this->buildCombinedQueryFor([
            'query' => ['match' => ['name' => 'lily']],
            'sort' => [['name.keyword' => 'asc']],
        ]);

        $this->assertSame([['name.keyword' => 'asc']], $result['sort']);
        $this->assertTrue($result['track_scores']);
        $this->assertArrayNotHasKey('highlight', $result);
    }

    public function testBuildCombinedQueryResolvesExpressionsBeforeValidatingThem(): void
    {
        $expressionService = $this->prophesize(ExpressionService::class);
        $expressionService
            ->runExpression('someExpression', Argument::any())
            ->willReturn(['script' => ['source' => 'true']]);
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('https://mock.dev/error');
        $factory = new Client400BadContentExceptionFactory($urlGenerator);

        $userId = Uuid::fromString('02IiNr0G8viOVKkeeEiCB89pEDlc8Mwl2SaCa');
        $authProvider = $this->prophesize(AuthProvider::class);
        $authProvider->getUserId()->willReturn($userId);
        $accessChecker = $this->prophesize(AccessChecker::class);
        $accessChecker->getUsersGroups(Argument::is($userId))->willReturn([]);

        $listener = $this->buildElasticsearchQueryDslMixinSearchStepEventListener(
            authProvider: $authProvider->reveal(),
            accessChecker: $accessChecker->reveal(),
            expressionService: $expressionService->reveal(),
            client400BadContentExceptionFactory: $factory
        );
        $method = new ReflectionMethod(ElasticsearchQueryDslMixinSearchStepEventListener::class, 'buildCombinedQuery');
        $event = new SearchStepEvent(SearchStepType::ELASTICSEARCH_QUERY_DSL_MIXIN, ['bool' => ['filter' => '{{someExpression}}']], []);

        try {
            $method->invokeArgs($listener, [$event]);
            $this->fail('Expected the script which was returned by the expression to be rejected.');
        } catch (Client400BadContentException $exception) {
            $this->assertStringContainsString('scripts are not supported', $exception->getDetail());
        }
    }

    public function testOnSearchStepEventReturnsEarlyWhenEventIsOfWrongType(): void
    {
        $elasticsearchQueryDslMixinSearchStepEventListener = $this->buildElasticsearchQueryDslMixinSearchStepEventListener();

        $event = new SearchStepEvent(
            SearchStepType::ELEMENT_HYDRATION,
            null,
            []
        );

        $elasticsearchQueryDslMixinSearchStepEventListener->onSearchStepEvent($event);

        $this->assertFalse($event->isPropagationStopped());
    }

    /**
     * The client is final and its endpoint methods are not part of the interface, so a real client answers from the
     * given handler instead of a mock; the handler receives the request which was sent.
     */
    private function buildElasticsearchClient(callable $handler): Client
    {
        return ClientBuilder::create()
            ->setHttpClient(new GuzzleClient(['handler' => HandlerStack::create(new MockHandler([$handler]))]))
            ->build();
    }

    public function testOnSearchStepEventThrowsIfResultOfElasticsearchQueryIsOfWrongType(): void
    {
        $parameterBagInterface = $this->prophesize(ParameterBagInterface::class);
        $parameterBagInterface
            ->get(Argument::is('kernel.environment'))
            ->shouldBeCalledOnce()
            ->willReturn('prod');

        /** @var ObjectProphecy<UrlGeneratorInterface> $urlGenerator */
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator
            ->generate(
                Argument::is('exception-detail'),
                Argument::is(['code' => '500', 'name' => 'internal-server-error']),
                Argument::is(UrlGeneratorInterface::ABSOLUTE_URL)
            )
            ->shouldBeCalledOnce()
            ->willReturn('https://mock.dev/123');
        $urlGenerator = $urlGenerator->reveal();
        $logger = TestLogger::create();
        $server500InternalServerErrorExceptionFactory = new Server500InternalServerErrorExceptionFactory(
            $urlGenerator,
            $parameterBagInterface->reveal(),
            $logger
        );

        // an asynchronous client answers with a promise instead of a response, the stub never opens a connection
        $asyncHttpClient = new class implements HttpAsyncClient {
            public function sendAsyncRequest(RequestInterface $request): Promise
            {
                return new FulfilledPromise(new Response(200, ['X-Elastic-Product' => 'Elasticsearch'], '{}'));
            }
        };
        $elasticClient = ClientBuilder::create()->setAsyncHttpClient($asyncHttpClient)->setHosts(['http://localhost:1'])->build();
        $elasticClient->setAsync(true);

        $elasticEntityManager = $this->prophesize(ElasticEntityManager::class);
        $elasticEntityManager
            ->getClient()
            ->shouldBeCalledOnce()
            ->willReturn($elasticClient);

        $authProvider = $this->prophesize(AuthProvider::class);
        $authProvider->getUserId()->willReturn(Uuid::generate());
        $accessChecker = $this->prophesize(AccessChecker::class);
        $accessChecker->getUsersGroups(Argument::any())->willReturn([]);

        $elasticsearchQueryDslMixinSearchStepEventListener = $this->buildElasticsearchQueryDslMixinSearchStepEventListener(
            authProvider: $authProvider->reveal(),
            accessChecker: $accessChecker->reveal(),
            elasticEntityManager: $elasticEntityManager->reveal(),
            server500InternalServerErrorExceptionFactory: $server500InternalServerErrorExceptionFactory
        );

        $event = new SearchStepEvent(
            SearchStepType::ELASTICSEARCH_QUERY_DSL_MIXIN,
            ['exists' => ['field' => 'name']],
            []
        );

        try {
            $elasticsearchQueryDslMixinSearchStepEventListener->onSearchStepEvent($event);
            $this->fail('Expected exception to be thrown.');
        } catch (Server500InternalServerErrorException $exception) {
            // production hides the detail, the actual reason is only logged
            $this->assertSame('Internal server error, see log.', $exception->getDetail());
        }
        $loggedMessages = array_map(static fn ($record) => (string) $record->message, $logger->records->all());
        $this->assertContains('Unknown response type for elastic search query.', $loggedMessages);
    }

    public function testOnSearchStepEventHandlesEventCorrectly(): void
    {
        $firstId = Uuid::generate();
        $secondId = Uuid::generate();
        $sentRequest = null;
        $elasticClient = $this->buildElasticsearchClient(static function (RequestInterface $request) use (&$sentRequest, $firstId, $secondId) {
            $sentRequest = $request;

            return new Response(
                200,
                ['X-Elastic-Product' => 'Elasticsearch', 'Content-Type' => 'application/json'],
                (string) json_encode([
                    'hits' => [
                        'total' => ['value' => 2],
                        'max_score' => 1.5,
                        'hits' => [
                            ['_id' => $firstId->toString(), '_index' => 'node_data', '_score' => 1.5, 'highlight' => ['name' => ['<em>a</em>']]],
                            ['_id' => $secondId->toString(), '_index' => 'relation_owns', '_score' => 0.5, 'sort' => [3]],
                        ],
                    ],
                ])
            );
        });

        $elasticEntityManager = $this->prophesize(ElasticEntityManager::class);
        $elasticEntityManager->getClient()->shouldBeCalledOnce()->willReturn($elasticClient);

        $graphStructureService = $this->prophesize(GraphStructureService::class);
        $graphStructureService->getTypeFromElasticIndex('node_data')->willReturn('Data');
        $graphStructureService->getTypeFromElasticIndex('relation_owns')->willReturn('OWNS');

        $authProvider = $this->prophesize(AuthProvider::class);
        $authProvider->getUserId()->willReturn(Uuid::generate());
        $accessChecker = $this->prophesize(AccessChecker::class);
        $accessChecker->getUsersGroups(Argument::any())->willReturn([]);

        $elasticsearchQueryDslMixinSearchStepEventListener = $this->buildElasticsearchQueryDslMixinSearchStepEventListener(
            authProvider: $authProvider->reveal(),
            accessChecker: $accessChecker->reveal(),
            elasticEntityManager: $elasticEntityManager->reveal(),
            graphStructureService: $graphStructureService->reveal(),
        );

        $event = new SearchStepEvent(
            SearchStepType::ELASTICSEARCH_QUERY_DSL_MIXIN,
            ['exists' => ['field' => 'name']],
            ['page' => 2, 'pageSize' => 10]
        );

        $elasticsearchQueryDslMixinSearchStepEventListener->onSearchStepEvent($event);

        $this->assertTrue($event->isPropagationStopped());
        $results = $event->getResults();
        $this->assertSame(2, $results['totalHits']);
        $this->assertSame(1.5, $results['maxScore']);
        $this->assertCount(2, $results['elements']);
        $this->assertTrue($firstId->equals($results['elements'][0]['id']));
        $this->assertSame('Data', $results['elements'][0]['type']);
        $this->assertSame(['score' => 1.5, 'highlight' => ['name' => ['<em>a</em>']]], $results['elements'][0]['metadata']);
        $this->assertSame('OWNS', $results['elements'][1]['type']);
        $this->assertSame(['score' => 0.5, 'sort' => [3]], $results['elements'][1]['metadata']);
        $this->assertSame([
            $firstId->toString() => ['score' => 1.5, 'highlight' => ['name' => ['<em>a</em>']]],
            $secondId->toString() => ['score' => 0.5, 'sort' => [3]],
        ], $event->getElementMetadata());
        $this->assertArrayHasKey('duration', $event->getDebugData());

        // the request which was sent: all indices, the requested page and the access restriction around the user query
        $this->assertNotNull($sentRequest);
        $this->assertSame('/%2A/_search', $sentRequest->getUri()->getPath());
        $this->assertStringContainsString('include_named_queries_score=true', $sentRequest->getUri()->getQuery());
        $body = json_decode((string) $sentRequest->getBody(), true);
        $this->assertSame(10, $body['from']);
        $this->assertSame(10, $body['size']);
        $this->assertSame(['_id'], $body['_source']);
        $this->assertStringContainsString('"field":"name"', (string) json_encode($body['query']));
    }

    public function testAccessFilterIsAddedToEveryKnnQueryAndUnnamedKnnQueriesAreNamedAfterTheirField(): void
    {
        $listener = $this->buildElasticsearchQueryDslMixinSearchStepEventListener();
        $method = new ReflectionMethod($listener, 'prepareKnnQueries');
        $accessFilter = ['bool' => ['should' => [['term' => ['_usersWithSearchAccess.keyword' => ['value' => 'u']]]], 'minimum_should_match' => 1]];

        $query = [
            'bool' => [
                'should' => [
                    ['knn' => ['field' => 'a', 'query_vector' => [1.0, 2.0], 'num_candidates' => 10]],
                    ['knn' => ['field' => 'b', 'query_vector' => [1.0, 2.0], 'filter' => ['term' => ['x' => 1]]]],
                    ['knn' => ['field' => 'c', 'query_vector' => [1.0, 2.0], 'filter' => [['term' => ['x' => 1]], ['term' => ['y' => 2]]]]],
                    // a second kNN query of the same field, and one which is named already
                    ['knn' => ['field' => 'a', 'query_vector' => [3.0, 4.0]]],
                    ['knn' => ['field' => 'a', 'query_vector' => [5.0, 6.0], '_name' => 'mine']],
                    // a field which is named knn is no kNN query
                    ['term' => ['knn' => ['value' => 'x']]],
                ],
            ],
        ];
        // the name `b` is used by another query
        $usedNames = ['b' => true];

        $this->assertSame([
            'bool' => [
                'should' => [
                    ['knn' => ['field' => 'a', 'query_vector' => [1.0, 2.0], 'num_candidates' => 10, 'filter' => [$accessFilter], '_name' => 'a']],
                    ['knn' => ['field' => 'b', 'query_vector' => [1.0, 2.0], 'filter' => [['term' => ['x' => 1]], $accessFilter], '_name' => 'b#2']],
                    ['knn' => ['field' => 'c', 'query_vector' => [1.0, 2.0], 'filter' => [['term' => ['x' => 1]], ['term' => ['y' => 2]], $accessFilter], '_name' => 'c']],
                    ['knn' => ['field' => 'a', 'query_vector' => [3.0, 4.0], 'filter' => [$accessFilter], '_name' => 'a#2']],
                    ['knn' => ['field' => 'a', 'query_vector' => [5.0, 6.0], '_name' => 'mine', 'filter' => [$accessFilter]]],
                    ['term' => ['knn' => ['value' => 'x']]],
                ],
            ],
        ], $method->invokeArgs($listener, [$query, $accessFilter, &$usedNames]));
    }

    public function testNamesOfQueriesAreCollected(): void
    {
        $listener = $this->buildElasticsearchQueryDslMixinSearchStepEventListener();
        $method = new ReflectionMethod($listener, 'collectQueryNames');

        $this->assertSame(['x' => true, 'y' => true], $method->invoke($listener, ['bool' => ['must' => [['match' => ['f' => ['query' => 'a', '_name' => 'x']]], ['knn' => ['_name' => 'y']]]]]));
    }
}
