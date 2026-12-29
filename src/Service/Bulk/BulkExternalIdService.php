<?php

declare(strict_types=1);

namespace App\Service\Bulk;

use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Factory\Exception\Client424FailedDependencyExceptionFactory;
use App\Service\ExternalId\ExternalCollectionService;
use App\Service\ExternalId\ExternalIdService;
use App\Type\Bulk\BulkLine;
use App\Type\Bulk\BulkMethod;
use App\Type\Bulk\BulkRequest;
use App\Type\ExternalId;
use App\Type\Uuid;
use Throwable;

/**
 * Turns the external ids of a bulk request into element ids before anything is written, so that the lines are processed
 * like all others. Relations can refer to nodes which are created by the same request.
 */
class BulkExternalIdService
{
    public function __construct(
        private ExternalIdService $externalIdService,
        private ExternalCollectionService $externalCollectionService,
        private BulkProblemService $bulkProblemService,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
        private Client404NotFoundExceptionFactory $client404NotFoundExceptionFactory,
        private Client424FailedDependencyExceptionFactory $client424FailedDependencyExceptionFactory,
    ) {
    }

    /**
     * Resolves the elements of `PUT`, `PATCH` and `DELETE` lines. An element can be targeted once, also if one line
     * uses its id and another one its external id.
     *
     * @param list<BulkLine> $lines
     */
    public function resolveTargets(array $lines): void
    {
        $externalIds = [];
        foreach ($lines as $line) {
            if (!$line->isDone() && BulkMethod::POST !== $line->method && null !== $line->externalId) {
                $externalIds[] = $line->externalId;
            }
        }
        if ([] === $externalIds) {
            return;
        }
        $resolved = $this->externalIdService->resolveMany($externalIds);

        /** @var array<string, int> $targets line number by element id */
        $targets = [];
        foreach ($lines as $line) {
            if (null !== $line->externalId && BulkMethod::POST !== $line->method && !$line->isDone()) {
                $line->id = $resolved[$line->externalId->toString()] ?? null;
                if (null === $line->id) {
                    $this->bulkProblemService->failLine($line, $this->client404NotFoundExceptionFactory->createFromTemplate());
                    continue;
                }
            }
            if (null === $line->id) {
                continue;
            }
            $id = $line->id->toString();
            if (isset($targets[$id]) && !$line->isDone()) {
                $this->bulkProblemService->failLine($line, $this->client400BadContentExceptionFactory->createFromDetail(sprintf("An element can only be targeted once per request, the element with id '%s' is already targeted by line %d.", $id, $targets[$id])));
                continue;
            }
            $targets[$id] ??= $line->number;
        }
    }

    /**
     * Checks the collections of the `POST` lines with an external id and reserves their ids.
     *
     * @param list<BulkLine> $lines
     */
    public function claim(BulkRequest $request, array $lines): void
    {
        /** @var array<string, string|Throwable> $collections element type or refusal by collection id */
        $collections = [];
        /** @var list<array{line: BulkLine, externalId: ExternalId}> $claimable */
        $claimable = [];
        foreach ($lines as $line) {
            $externalId = $line->externalId;
            if ($line->isDone() || BulkMethod::POST !== $line->method || null === $externalId) {
                continue;
            }
            try {
                $this->prepare($request, $line, $externalId, $collections);
                $claimable[] = ['line' => $line, 'externalId' => $externalId];
            } catch (Throwable $throwable) {
                $this->bulkProblemService->failLine($line, $throwable);
            }
        }

        foreach (array_chunk($claimable, BulkRequestService::CHUNK_SIZE) as $chunk) {
            try {
                $claims = $this->externalIdService->claim(array_map(static fn (array $item): ExternalId => $item['externalId'], $chunk));
            } catch (Throwable $throwable) {
                foreach (array_column($chunk, 'line') as $line) {
                    $this->bulkProblemService->failLine($line, $throwable, 'The element was not written.');
                }
                continue;
            }
            foreach ($chunk as ['line' => $line, 'externalId' => $externalId]) {
                $claim = $claims[$externalId->toString()];
                // an element which exists already keeps its id, so that relations of this request can refer to it
                $line->id = $claim->elementId;
                if (null !== $claim->refusal) {
                    $this->bulkProblemService->failLine($line, $claim->refusal);
                    continue;
                }
                $line->claim = $claim;
            }
        }
    }

    /**
     * Resolves `start` and `end` of new relations which are external ids.
     *
     * @param list<BulkLine> $lines
     */
    public function resolveEnds(array $lines): void
    {
        /** @var array<string, Uuid|null> $created ids of the elements which the request creates, by external id */
        $created = [];
        $unknown = [];
        foreach ($lines as $line) {
            if (BulkMethod::POST === $line->method && null !== $line->externalId) {
                $created[$line->externalId->toString()] = $line->id;
            }
        }
        foreach ($lines as $line) {
            foreach ([$line->startExternalId, $line->endExternalId] as $externalId) {
                if (!$line->isDone() && null !== $externalId && !isset($created[$externalId->toString()])) {
                    $unknown[] = $externalId;
                }
            }
        }
        $resolved = $this->externalIdService->resolveMany($unknown);

        foreach ($lines as $line) {
            if ($line->isDone()) {
                continue;
            }
            try {
                if (null !== $line->startExternalId) {
                    $line->startId = $this->resolveEnd('start', $line->startExternalId, $created, $resolved);
                }
                if (null !== $line->endExternalId) {
                    $line->endId = $this->resolveEnd('end', $line->endExternalId, $created, $resolved);
                }
            } catch (Throwable $throwable) {
                $this->bulkProblemService->failLine($line, $throwable, 'The element was not written.');
            }
        }
    }

    /**
     * Finishes the claims of lines which have been processed: created elements keep their external id, the others
     * release it.
     *
     * @param list<BulkLine> $lines
     */
    public function finish(array $lines): void
    {
        $completed = [];
        $aborted = [];
        foreach ($lines as $line) {
            if (null === $line->claim) {
                continue;
            }
            if ($line->isDone() && !$line->isFailed()) {
                $completed[] = $line->claim;
            } else {
                $aborted[] = $line->claim;
            }
            $line->claim = null;
        }
        $this->externalIdService->complete($completed);
        $this->externalIdService->abort($aborted);
    }

    /**
     * @param list<BulkLine> $lines
     */
    public function refresh(array $lines): void
    {
        $claims = [];
        foreach ($lines as $line) {
            if (null !== $line->claim) {
                $claims[] = $line->claim;
            }
        }
        $this->externalIdService->refresh($claims);
    }

    /**
     * @param array<string, string|Throwable> $collections
     */
    private function prepare(BulkRequest $request, BulkLine $line, ExternalId $externalId, array &$collections): void
    {
        $collectionId = $externalId->collection->toString();
        if (null !== $request->parentId && !$externalId->collection->equals($request->parentId)) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("The element with id '%s' is not the external collection of the external id, use POST /%s or POST /.", $request->parentId->toString(), $collectionId));
        }
        if (!isset($collections[$collectionId])) {
            try {
                $collections[$collectionId] = $this->externalCollectionService->assertMayCreateIn($request->userId, $externalId->collection);
            } catch (Throwable $throwable) {
                $collections[$collectionId] = $throwable;
            }
        }
        $elementType = $collections[$collectionId];
        if ($elementType instanceof Throwable) {
            throw $elementType;
        }
        $line->type = $this->externalCollectionService->assertType($line->type, $elementType);
    }

    /**
     * @param array<string, Uuid|null> $created
     * @param array<string, Uuid>      $resolved
     */
    private function resolveEnd(string $field, ExternalId $externalId, array $created, array $resolved): Uuid
    {
        $id = $externalId->toString();
        if (array_key_exists($id, $created)) {
            return $created[$id] ?? throw $this->client424FailedDependencyExceptionFactory->createFromDetail(sprintf("The element of '%s' could not be created.", $field));
        }

        return $resolved[$id] ?? throw $this->client404NotFoundExceptionFactory->createFromTemplate();
    }
}
