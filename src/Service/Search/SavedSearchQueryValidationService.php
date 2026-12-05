<?php

declare(strict_types=1);

namespace App\Service\Search;

use App\Antlr\CypherPathSubsetGrammar;
use App\Exception\Client400BadContentException;
use App\Exception\Client400BadGrammarException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Type\SearchStepType;

/**
 * Validates the pipeline which is stored in `data.query` of a `SavedSearch`: an object with the list of `steps` and
 * optional default `parameters`.
 *
 * The validation is static, i.e. it needs neither a user nor data: the structure is checked (unknown properties are
 * rejected, as they are most likely typos which would silently do nothing) as well as everything about a step which can
 * be known without running it, like the grammar of a Cypher path query or the unsupported features of an Elasticsearch
 * query. It runs on every write to `query` and again before every run, as the rules can change between versions.
 *
 * @phpstan-import-type Step from SearchPipelineService
 */
class SavedSearchQueryValidationService
{
    public const string PATH = 'query';

    private const array QUERY_PROPERTIES = ['steps', 'parameters'];
    private const array STEP_PROPERTIES = ['type', 'query', 'parameters'];

    public function __construct(
        private SearchPipelineService $searchPipelineService,
        private ElasticsearchQueryDefinitionService $elasticsearchQueryDefinitionService,
        private CypherPathSubsetGrammar $cypherPathSubsetGrammar,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
    ) {
    }

    /**
     * @return array{steps: list<Step>, parameters: array<string, mixed>} the parsed pipeline
     *
     * @throws Client400BadContentException
     */
    public function validate(mixed $query): array
    {
        if (!is_array($query) || array_is_list($query)) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate(self::PATH, 'object with the properties steps and parameters', $query);
        }
        /** @var array<string, mixed> $query */
        $query = $query;
        foreach (array_keys($query) as $property) {
            if (!in_array($property, self::QUERY_PROPERTIES, true)) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("Unknown property '%s' in '%s', supported properties are: %s.", $property, self::PATH, implode(', ', self::QUERY_PROPERTIES)));
            }
        }

        $path = self::PATH.'.';
        $parameters = $this->searchPipelineService->parseGlobalParameters($query, $path);
        $this->assertStepPropertiesAreKnown($query);
        $steps = $this->searchPipelineService->parseSteps($query, $path);
        if ([] === $steps) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate($path.'steps', 'array with at least one step', []);
        }
        foreach ($steps as $index => $step) {
            $this->validateStep($step, $index);
        }

        return ['steps' => $steps, 'parameters' => $parameters];
    }

    /**
     * @param array<string, mixed> $query
     */
    private function assertStepPropertiesAreKnown(array $query): void
    {
        $steps = $query['steps'] ?? null;
        if (!is_array($steps)) {
            return; // reported by the parser
        }
        foreach (array_values($steps) as $index => $step) {
            if (!is_array($step)) {
                continue; // reported by the parser
            }
            foreach (array_keys($step) as $property) {
                if (!in_array($property, self::STEP_PROPERTIES, true)) {
                    throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("Unknown property '%s' in '%s.steps[%d]', supported properties are: %s.", $property, self::PATH, $index, implode(', ', self::STEP_PROPERTIES)));
                }
            }
        }
    }

    /**
     * @param Step $step
     */
    private function validateStep(array $step, int $index): void
    {
        $path = sprintf('%s.steps[%d].query', self::PATH, $index);
        $query = $step['query'];
        switch ($step['type']) {
            case SearchStepType::CYPHER_PATH_SUBSET:
                if (!is_string($query) || '' === trim($query)) {
                    throw $this->client400BadContentExceptionFactory->createFromTemplate($path, 'non-empty string', $query);
                }
                try {
                    $this->cypherPathSubsetGrammar->prepareQuery($query);
                } catch (Client400BadGrammarException $exception) {
                    throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("The Cypher path query at '%s' is not valid: %s", $path, $exception->getDetail()), $exception);
                }
                break;
            case SearchStepType::ELASTICSEARCH_QUERY_DSL_MIXIN:
                if (!is_array($query)) {
                    throw $this->client400BadContentExceptionFactory->createFromTemplate($path, 'object', $query);
                }
                $this->elasticsearchQueryDefinitionService->parse($query);
                break;
            case SearchStepType::TEXT_EMBEDDING:
                if (!is_string($query) || '' === trim($query)) {
                    throw $this->client400BadContentExceptionFactory->createFromTemplate($path, 'non-empty string, the text or an expression which returns it', $query);
                }
                break;
            case SearchStepType::ELEMENT_HYDRATION:
                if (null === $query) {
                    if (0 === $index) {
                        throw $this->client400BadContentExceptionFactory->createFromTemplate($path, 'object with the property elementIds, as the step has no previous step to take the elements from', $query);
                    }
                    break;
                }
                if (!is_array($query) || !array_key_exists('elementIds', $query)) {
                    throw $this->client400BadContentExceptionFactory->createFromTemplate($path, 'null or object with the property elementIds', $query);
                }
                break;
        }
    }
}
