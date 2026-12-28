<?php

declare(strict_types=1);

namespace App\Service\Worker;

use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use stdClass;
use Throwable;

/**
 * The PHP side of the Go extension `EmberNexus\Workers` (lib/Workers): which workers get a job for an event and which
 * priority queue `next` reads from. The extension keeps the workers in memory of the process; it is told the version
 * of the workers it should have and answers `needsReload` if it has another one, after which the definitions are loaded.
 *
 * Without the extension (e.g. an old image) nothing matches, which is logged once per process.
 */
#[WithMonologChannel('worker')]
class WorkerEngineService
{
    public const string EXTENSION_FUNCTION = 'EmberNexus\Workers\workersMatch';
    public const string MODE_ALL = '';
    public const string MODE_DEFERRED = 'deferred';
    public const string MODE_ONLY_PREVIOUS = 'onlyPrevious';

    private bool $missingExtensionLogged = false;

    public function __construct(
        private WorkerService $workerService,
        private WorkerVersionService $workerVersionService,
        private WorkerTypePatternService $workerTypePatternService,
        private LoggerInterface $logger,
    ) {
    }

    public function isAvailable(): bool
    {
        return function_exists(self::EXTENSION_FUNCTION);
    }

    /**
     * @param array<string, mixed> $parameters the variables of the rules, empty for probes
     *
     * @return array{hasCandidates: bool, matches: list<array{workerId: string, candidates: list<string>}>, errors: array<string, string>}
     */
    public function match(int $version, string $event, string $elementType, string $mode, array $parameters = [], bool $probeOnly = false): array
    {
        $empty = ['hasCandidates' => false, 'matches' => [], 'errors' => []];
        if (!$this->isAvailable()) {
            $this->logMissingExtension();

            return $empty;
        }
        $request = [
            'version' => $version,
            'event' => $event,
            'elementType' => $elementType,
            'mode' => $mode,
            'parameters' => [] === $parameters ? new stdClass() : $parameters,
            'timeoutMs' => 0,
            'probeOnly' => $probeOnly,
        ];
        $response = $this->call($request);
        if (true === ($response['needsReload'] ?? false)) {
            $this->load($version);
            $response = $this->call($request);
            if (true === ($response['needsReload'] ?? false)) {
                $this->logger->error('The workers could not be loaded into the extension, no jobs are created.');

                return $empty;
            }
        }
        if (isset($response['error']) && is_string($response['error'])) {
            $this->logger->error('Matching workers failed.', ['error' => $response['error']]);

            return $empty;
        }
        /** @var array<string, string> $errors */
        $errors = is_array($response['errors'] ?? null) ? $response['errors'] : [];
        foreach ($errors as $workerId => $message) {
            $this->logger->notice('The rule of a worker could not be evaluated, the worker does not match.', ['worker' => $workerId, 'error' => $message]);
        }

        /** @var list<array{workerId: string, candidates: list<string>}> $matches */
        $matches = is_array($response['matches'] ?? null) ? $response['matches'] : [];

        return ['hasCandidates' => true === ($response['hasCandidates'] ?? false), 'matches' => $matches, 'errors' => $errors];
    }

    /**
     * Picks the priority queue `next` reads from, with smooth weighted round robin; null if all queues are empty.
     *
     * @param list<string>       $order
     * @param array<string, int> $weights
     * @param list<string>       $nonEmpty
     */
    public function pickPriority(string $workerId, array $order, array $weights, array $nonEmpty): ?string
    {
        if ([] === $nonEmpty) {
            return null;
        }
        if (!$this->isAvailable()) {
            // without the extension the highest non-empty priority wins
            foreach ($order as $priority) {
                if (in_array($priority, $nonEmpty, true)) {
                    return $priority;
                }
            }

            return null;
        }
        $response = $this->decode(\EmberNexus\Workers\workersPickPriority(\Safe\json_encode(['worker' => $workerId, 'order' => $order, 'weights' => $weights, 'nonEmpty' => $nonEmpty])));
        /** @psalm-suppress MixedAssignment */
        $priority = $response['priority'] ?? '';

        return is_string($priority) && '' !== $priority ? $priority : null;
    }

    /**
     * Loads the current workers into the extension.
     */
    public function load(int $version): void
    {
        $workers = [];
        foreach ($this->workerService->getAll() as $worker) {
            $workers[] = [
                'id' => $worker->id->toString(),
                'name' => $worker->name,
                'enabled' => $worker->enabled,
                'hasUser' => null !== $worker->userId,
                'priority' => $worker->priority,
                'exclusiveKey' => $worker->exclusiveKey ?? '',
                'events' => $worker->events,
                'types' => $worker->types,
                'rule' => $worker->rule ?? '',
                'usesPrevious' => $worker->ruleUsesPrevious,
            ];
        }
        $response = $this->decode(\EmberNexus\Workers\workersLoad(\Safe\json_encode([
            'version' => $version,
            'internalTypes' => $this->workerTypePatternService->getInternalTypes(),
            'workers' => $workers,
        ])));
        if (isset($response['error'])) {
            $this->logger->error('Loading the workers into the extension failed.', ['error' => $response['error']]);
        }
    }

    public function getCurrentVersion(): int
    {
        return $this->workerVersionService->getVersion();
    }

    /**
     * @param array<string, mixed> $request
     *
     * @return array<string, mixed>
     */
    private function call(array $request): array
    {
        try {
            return $this->decode(\EmberNexus\Workers\workersMatch(\Safe\json_encode($request)));
        } catch (Throwable $throwable) {
            $this->logger->error('The worker extension failed.', ['exception' => $throwable->getMessage()]);

            return ['error' => $throwable->getMessage()];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $json): array
    {
        /** @psalm-suppress MixedAssignment */
        $decoded = \Safe\json_decode($json, true);

        /** @var array<string, mixed> */
        return is_array($decoded) ? $decoded : [];
    }

    private function logMissingExtension(): void
    {
        if ($this->missingExtensionLogged) {
            return;
        }
        $this->missingExtensionLogged = true;
        $this->logger->warning('The PHP extension EmberNexus\Workers is not available, workers do not get jobs. Rebuild the image.');
    }
}
