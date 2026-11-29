<?php

declare(strict_types=1);

namespace App\Service\Search;

use App\EventSystem\SearchStep\Event\SearchStepEvent;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client400MissingPropertyExceptionFactory;
use App\Service\SearchStepFailureService;
use App\Type\SearchStepType;
use Psr\EventDispatcher\EventDispatcherInterface;
use Throwable;

/**
 * Parses and runs search pipelines, i.e. lists of search steps with global parameters. Used by `POST /search`, which
 * receives the pipeline with the request, and by `POST /search/<uuid>`, which runs the pipeline of a saved search. The
 * pipeline always runs as the current user, the steps decide what they are allowed to see.
 *
 * @phpstan-type Step array{type: SearchStepType, query: string|array<string, mixed>|null, parameters: array<string, mixed>}
 */
class SearchPipelineService
{
    public function __construct(
        private EventDispatcherInterface $eventDispatcher,
        private SearchStepFailureService $searchStepFailureService,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
        private Client400MissingPropertyExceptionFactory $client400MissingPropertyExceptionFactory,
    ) {
    }

    /**
     * @param array<string, mixed> $body
     */
    public function parseDebug(array $body): bool
    {
        if (!array_key_exists('debug', $body)) {
            return false;
        }
        $debug = $body['debug'];
        if (!is_bool($debug)) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate('debug', 'bool', $debug);
        }

        return $debug;
    }

    /**
     * @param array<string, mixed> $body
     * @param string               $path prefix of the property path in error messages, e.g. `query.`
     *
     * @return array<string, mixed>
     */
    public function parseGlobalParameters(array $body, string $path = ''): array
    {
        if (!array_key_exists('parameters', $body)) {
            return [];
        }
        if (!is_array($body['parameters'])) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate($path.'parameters', 'array', $body['parameters']);
        }

        /** @var array<string, mixed> $globalParameters */
        $globalParameters = $body['parameters'];

        return $globalParameters;
    }

    /**
     * @param array<string, mixed> $body
     * @param string               $path prefix of the property path in error messages, e.g. `query.`
     *
     * @return list<Step>
     */
    public function parseSteps(array $body, string $path = ''): array
    {
        if (!array_key_exists('steps', $body)) {
            throw $this->client400MissingPropertyExceptionFactory->createFromTemplate($path.'steps', 'array');
        }
        $steps = $body['steps'];
        if (!is_array($steps)) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate($path.'steps', 'array', $steps);
        }

        // force non-associative array
        $normalizedSteps = [];
        foreach (array_values($steps) as $index => $step) {
            if (!is_array($step)) {
                throw $this->client400BadContentExceptionFactory->createFromTemplate(sprintf('%ssteps[%d]', $path, $index), 'object', $step);
            }
            /** @var array<string, mixed> $step */
            $stepPath = sprintf('%ssteps[%d]', $path, $index);
            $normalizedSteps[] = [
                'type' => $this->parseStepType($step, $stepPath),
                'query' => $this->parseStepQuery($step, $stepPath),
                'parameters' => $this->parseStepParameters($step, $stepPath),
            ];
        }

        return $normalizedSteps;
    }

    /**
     * @param list<Step>           $steps
     * @param array<string, mixed> $globalParameters
     * @param bool                 $revealQuery      if false, failures never explain which step failed or why: debug data and
     *                                               diagnostics contain the query, which the caller is not allowed to see
     *
     * @return array{results: mixed[], debug: list<array<string, mixed>>}
     */
    public function run(array $steps, array $globalParameters, bool $revealQuery = true): array
    {
        $stepResults = [];
        /** @var array<string, array<int, array<string, mixed>>> $elementMetadata */
        $elementMetadata = [];
        $lastStepResults = [];
        $debugData = [];
        foreach ($steps as $index => $step) {
            $parameters = [
                ...$globalParameters,
                ...$step['parameters'],
                'stepResults' => $stepResults,
            ];

            $event = new SearchStepEvent(
                $step['type'],
                $step['query'],
                $parameters,
                $elementMetadata
            );
            try {
                $this->eventDispatcher->dispatch($event);
            } catch (Throwable $t) {
                throw $this->searchStepFailureService->createException($index, $event, $debugData, $t, $revealQuery);
            }

            foreach ($event->getElementMetadata() as $elementId => $metadata) {
                $elementMetadata[$elementId][$index] = $metadata;
            }

            $lastStepResults = $event->getResults();
            $stepResults[] = $lastStepResults;
            $debugData[] = $event->getDebugData();
        }

        return [
            'results' => $lastStepResults,
            'debug' => $debugData,
        ];
    }

    /**
     * @param array<string, mixed> $step
     */
    private function parseStepType(array $step, string $stepPath): SearchStepType
    {
        if (!array_key_exists('type', $step)) {
            throw $this->client400MissingPropertyExceptionFactory->createFromTemplate($stepPath.'.type', 'string');
        }
        $type = $step['type'];
        if (!is_string($type)) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate($stepPath.'.type', 'string', $type);
        }
        $searchStepType = SearchStepType::tryFrom($type);
        if (null === $searchStepType) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate($stepPath.'.type', implode(' | ', array_map(static fn (SearchStepType $case): string => $case->value, SearchStepType::cases())), $type);
        }

        return $searchStepType;
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return string|array<string, mixed>|null
     */
    private function parseStepQuery(array $step, string $stepPath): string|array|null
    {
        if (!array_key_exists('query', $step)) {
            return null;
        }
        if (!(is_string($step['query']) || is_array($step['query']) || is_null($step['query']))) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate($stepPath.'.query', 'null | string | array', $step['query']);
        }

        /** @var string|array<string, mixed>|null $query */
        $query = $step['query'];

        return $query;
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    private function parseStepParameters(array $step, string $stepPath): array
    {
        if (!array_key_exists('parameters', $step)) {
            return [];
        }
        if (!is_array($step['parameters'])) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate($stepPath.'.parameters', 'array', $step['parameters']);
        }

        /** @var array<string, mixed> $stepParameters */
        $stepParameters = $step['parameters'];

        return $stepParameters;
    }
}
