<?php

declare(strict_types=1);

namespace App\EventSystem\SearchStep\EventListener;

use App\EventSystem\SearchStep\Event\SearchStepEvent;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Server500InternalServerErrorExceptionFactory;
use App\Helper\ElasticsearchClientHelper;
use App\Security\AccessChecker;
use App\Security\AuthProvider;
use App\Service\CapabilityReadAccessService;
use App\Service\ExpressionService;
use App\Service\GraphStructureService;
use App\Service\Search\ElasticsearchQueryDefinitionService;
use App\Type\SearchStepType;
use App\Type\Uuid;
use Elastic\Elasticsearch\Response\Elasticsearch;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Syndesi\ElasticEntityManager\Type\EntityManager as ElasticEntityManager;

class ElasticsearchQueryDslMixinSearchStepEventListener
{
    public const SearchStepType TYPE = SearchStepType::ELASTICSEARCH_QUERY_DSL_MIXIN;

    public function __construct(
        private AuthProvider $authProvider,
        private AccessChecker $accessChecker,
        private ElasticEntityManager $elasticEntityManager,
        private ExpressionService $expressionService,
        private GraphStructureService $graphStructureService,
        private ElasticsearchQueryDefinitionService $elasticsearchQueryDefinitionService,
        private CapabilityReadAccessService $capabilityReadAccessService,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
        private Server500InternalServerErrorExceptionFactory $server500InternalServerErrorExceptionFactory,
    ) {
    }

    private function getIndices(SearchStepEvent $event): ?string
    {
        $parameters = $event->getParameters();
        $nodeTypes = [];
        if (array_key_exists('nodeTypes', $parameters)) {
            $rawNodeTypes = $parameters['nodeTypes'];
            if (!is_array($rawNodeTypes)) {
                throw $this->client400BadContentExceptionFactory->createFromTemplate('nodeTypes', 'array', $rawNodeTypes);
            }
            foreach ($rawNodeTypes as $index => $rawNodeType) {
                if (!is_string($rawNodeType)) {
                    throw $this->client400BadContentExceptionFactory->createFromTemplate(sprintf('nodeTypes[%d]', $index), 'string', $rawNodeType);
                }
                $nodeTypes[] = sprintf('node_%s', strtolower($rawNodeType));
            }
        }

        $relationTypes = [];
        if (array_key_exists('relationTypes', $parameters)) {
            $rawRelationTypes = $parameters['relationTypes'];
            if (!is_array($rawRelationTypes)) {
                throw $this->client400BadContentExceptionFactory->createFromTemplate('relationTypes', 'array', $rawRelationTypes);
            }
            foreach ($rawRelationTypes as $index => $rawRelationType) {
                if (!is_string($rawRelationType)) {
                    throw $this->client400BadContentExceptionFactory->createFromTemplate(sprintf('relationTypes[%d]', $index), 'string', $rawRelationType);
                }
                $relationTypes[] = sprintf('relation_%s', strtolower($rawRelationType));
            }
        }

        $indices = [...$nodeTypes, ...$relationTypes];
        $indices = array_values(array_unique($indices));
        sort($indices);

        /**
         * @psalm-suppress TypeDoesNotContainType
         */
        if (0 === count($indices)) {
            return '*';
        }

        // remove unknown indices
        $indicesWhichExist = [];
        foreach ($indices as $index) {
            if (null !== $this->graphStructureService->getTypeFromElasticIndex($index)) {
                $indicesWhichExist[] = $index;
            }
        }

        if (0 === count($indicesWhichExist)) {
            // no requested index exists in the database, but indices _were_ requested
            // -> the query would return zero results
            // -> do _not_ return '*'
            return null;
        }

        return implode(',', $indicesWhichExist);
    }

    /**
     * @psalm-suppress MixedAssignment
     *
     * @param array<string, mixed> $array
     * @param array<string, mixed> $parameters
     */
    private function executeExpressionsInQuery(array &$array, array $parameters): void
    {
        foreach ($array as $key => &$value) {
            if (is_array($value)) {
                /** @var array<string, mixed> $value */
                $this->executeExpressionsInQuery($value, $parameters);
            } elseif (is_string($value)) {
                if (str_starts_with($value, '{{') && str_ends_with($value, '}}')) {
                    $expression = substr($value, 2, -2);
                    $array[$key] = $this->expressionService->runExpression($expression, $parameters);
                }
            }
        }
    }

    /**
     * @return array{hits: array{total: array{value: int}, max_score: float|null, hits: list<array{_id: string, _index: string, _score: float|null, highlight?: array<string, list<string>>, sort?: list<mixed>, matched_queries?: array<string, float>}>}}
     */
    private function getResponseData(Elasticsearch $response): array
    {
        /** @var array{hits: array{total: array{value: int}, max_score: float|null, hits: list<array{_id: string, _index: string, _score: float|null, highlight?: array<string, list<string>>, sort?: list<mixed>, matched_queries?: array<string, float>}>}} $data */
        $data = $response->asArray();

        return $data;
    }

    /**
     * @return array<mixed>
     */
    private function formatElementResults(Elasticsearch $response): array
    {
        $elements = [];
        foreach ($this->getResponseData($response)['hits']['hits'] as $element) {
            $metadata = [
                'score' => $element['_score'],
            ];
            if (array_key_exists('highlight', $element)) {
                $metadata['highlight'] = $element['highlight'];
            }
            if (array_key_exists('sort', $element)) {
                $metadata['sort'] = $element['sort'];
            }
            if (array_key_exists('matched_queries', $element)) {
                $metadata['matchedQueries'] = $element['matched_queries'];
            }
            $elements[] = [
                'id' => Uuid::fromString($element['_id']),
                'type' => $this->graphStructureService->getTypeFromElasticIndex($element['_index']),
                'metadata' => $metadata,
            ];
        }

        return $elements;
    }

    /**
     * @param array<mixed> $elements
     *
     * @return array<string, array<string, mixed>>
     */
    private function getElementMetadata(array $elements): array
    {
        $elementMetadata = [];
        /** @var array{id: Uuid, metadata: array<string, mixed>} $element */
        foreach ($elements as $element) {
            $elementMetadata[$element['id']->toString()] = $element['metadata'];
        }

        return $elementMetadata;
    }

    /**
     * @return array<string, mixed>
     */
    private function getQueryFromEvent(SearchStepEvent $event): array
    {
        $query = $event->getQuery();
        if (!is_array($query)) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate('query', 'array', $query);
        }

        return $query;
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function getPageFromParameters(array $parameters): int
    {
        if (!array_key_exists('page', $parameters)) {
            return 1;
        }
        if (!is_int($parameters['page'])) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate('page', 'integer', $parameters['page']);
        }

        return $parameters['page'];
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function getPageSizeFromParameters(array $parameters): int
    {
        if (!array_key_exists('pageSize', $parameters)) {
            return 25;
        }
        if (!is_int($parameters['pageSize'])) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate('pageSize', 'integer', $parameters['pageSize']);
        }

        return $parameters['pageSize'];
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function getMinScoreFromParameters(array $parameters): int|float|null
    {
        if (!array_key_exists('minScore', $parameters)) {
            return null;
        }
        $minScore = $parameters['minScore'];
        if (!is_int($minScore) && !is_float($minScore) && null !== $minScore) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate('minScore', 'integer|float', $minScore);
        }

        return $minScore;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildCombinedQuery(SearchStepEvent $event): array
    {
        $input = $this->getQueryFromEvent($event);
        $parameters = $event->getParameters();

        // expressions are resolved first, as their results must be validated as well
        $this->executeExpressionsInQuery($input, $parameters);
        $definition = $this->elasticsearchQueryDefinitionService->parse($input);
        $query = $definition->query;
        $event->setResolvedQuery($query);

        $page = $this->getPageFromParameters($parameters);
        $pageSize = $this->getPageSizeFromParameters($parameters);
        $minScore = $this->getMinScoreFromParameters($parameters);

        $currentUserId = $this->authProvider->getUserId();

        $userGroups = $this->accessChecker->getUsersGroups($currentUserId);
        $stringUserGroups = [];
        foreach ($userGroups as $userGroup) {
            $stringUserGroups[] = $userGroup->toString();
        }

        $accessClauses = [
            [
                'terms' => [
                    '_groupsWithSearchAccess.keyword' => $stringUserGroups,
                ],
            ],
            [
                'term' => [
                    '_usersWithSearchAccess.keyword' => [
                        'value' => $currentUserId->toString(),
                    ],
                ],
            ],
        ];
        // search access is precomputed in the documents; nodes which a capability of the current request makes
        // readable, e.g. all users for `user.manage`, are matched by their index instead, see CapabilityReadAccessService
        foreach ($this->capabilityReadAccessService->getReadableLabels($currentUserId) as $label) {
            $accessClauses[] = [
                'term' => [
                    '_index' => sprintf('node_%s', strtolower($label)),
                ],
            ];
        }

        $accessFilter = [
            'bool' => [
                'should' => $accessClauses,
                'minimum_should_match' => 1,
            ],
        ];
        // Elasticsearch applies filters outside of a kNN query only to the k nearest documents it found, which could all
        // be inaccessible; filters inside are applied while searching, so k accessible documents are found
        $usedNames = $this->collectQueryNames($query);
        $query = $this->prepareKnnQueries($query, $accessFilter, $usedNames);

        $combinedQuery = [
            '_source' => [
                '_id',
            ],
            'from' => ($page - 1) * $pageSize,
            'size' => $pageSize,
            'min_score' => $minScore,
            'query' => [
                'bool' => [
                    'must' => [
                        $query,
                    ],
                    // filter context: the access conditions restrict the results without changing their scores
                    'filter' => [
                        $accessFilter,
                    ],
                ],
            ],
        ];
        if (null === $minScore) {
            unset($combinedQuery['min_score']);
        }
        if (null !== $definition->highlight) {
            $combinedQuery['highlight'] = $definition->highlight;
        }
        if (null !== $definition->sort) {
            $combinedQuery['sort'] = $definition->sort;
            // Elasticsearch only calculates scores if they are needed for sorting, but the score is part of the result
            $combinedQuery['track_scores'] = true;
        }

        return $combinedQuery;
    }

    /**
     * @param array<array-key, mixed> $query
     *
     * @return array<string, true> the names (`_name`) of the queries
     *
     * @psalm-suppress MixedAssignment
     */
    private function collectQueryNames(array $query): array
    {
        $names = [];
        foreach ($query as $key => $value) {
            if ('_name' === $key && is_string($value)) {
                $names[$value] = true;
            } elseif (is_array($value)) {
                $names = [...$names, ...$this->collectQueryNames($value)];
            }
        }

        return $names;
    }

    /**
     * Prepares every kNN query, i.e. every `knn` object with the properties `field` and `query_vector`, wherever it is
     * nested:
     *
     * - The access filter is added to its `filter`.
     * - Unnamed kNN queries are named after their field (`_name`), with a number for further kNN queries of the same
     *   field, so that their similarity scores are returned in `matchedQueries` of the metadata of each element.
     *
     * @param array<array-key, mixed> $query
     * @param array<string, mixed>    $accessFilter
     * @param array<string, true>     $usedNames    names of queries, extended by the generated names
     *
     * @return array<array-key, mixed>
     *
     * @psalm-suppress MixedAssignment
     */
    private function prepareKnnQueries(array $query, array $accessFilter, array &$usedNames): array
    {
        foreach ($query as $key => $value) {
            if (!is_array($value)) {
                continue;
            }
            if ('knn' === $key && !array_is_list($value) && array_key_exists('field', $value) && array_key_exists('query_vector', $value)) {
                $existingFilter = $value['filter'] ?? null;
                $filters = match (true) {
                    null === $existingFilter => [],
                    is_array($existingFilter) && array_is_list($existingFilter) => $existingFilter,
                    default => [$existingFilter],
                };
                $filters[] = $accessFilter;
                $value['filter'] = $filters;
                if (!array_key_exists('_name', $value) && is_string($value['field'])) {
                    $name = $value['field'];
                    for ($number = 2; array_key_exists($name, $usedNames); ++$number) {
                        $name = sprintf('%s#%d', $value['field'], $number);
                    }
                    $usedNames[$name] = true;
                    $value['_name'] = $name;
                }
                $query[$key] = $value;
                continue;
            }
            $query[$key] = $this->prepareKnnQueries($value, $accessFilter, $usedNames);
        }

        return $query;
    }

    #[AsEventListener]
    public function onSearchStepEvent(SearchStepEvent $event): void
    {
        if (self::TYPE !== $event->getType()) {
            return;
        }

        $event->addDebugData('step-handler', sprintf('%s (%s)', self::TYPE->value, self::class));

        $start = microtime(true);
        $event->addDebugData('start', $start);

        $indices = $this->getIndices($event);

        if (null === $indices) {
            $event->addDebugData('noRequestIndicesExist', 'Notice: None of the requested indices were found in the database, therefore short-circuiting the search request to zero results.');
            $event->setResults([
                'elements' => [],
                'totalHits' => 0,
                'maxScore' => 0,
            ]);
            $event->stopPropagation();

            return;
        }

        $combinedQuery = $this->buildCombinedQuery($event);
        $event->addDebugData('indices', $indices);
        $event->addDebugData('combinedQuery', $combinedQuery);

        /**
         * @psalm-suppress InvalidArgument
         */
        $response = ElasticsearchClientHelper::requireClient($this->elasticEntityManager->getClient())->search([
            'index' => $indices,
            // scores of named queries, e.g. of kNN queries, see prepareKnnQueries()
            'include_named_queries_score' => true,
            'body' => $combinedQuery,
        ]);

        if (!($response instanceof Elasticsearch)) {
            throw $this->server500InternalServerErrorExceptionFactory->createFromTemplate('Unknown response type for elastic search query.', ['response' => $response]);
        }

        $elements = $this->formatElementResults($response);
        $event->setElementMetadata($this->getElementMetadata($elements));
        $event->setResults([
            'elements' => $elements,
            'totalHits' => $this->getResponseData($response)['hits']['total']['value'],
            'maxScore' => $this->getResponseData($response)['hits']['max_score'],
        ]);

        $end = microtime(true);
        $event->addDebugData('end', $end);
        $event->addDebugData('duration', round($end - $start, 6));
        $event->stopPropagation();
    }
}
