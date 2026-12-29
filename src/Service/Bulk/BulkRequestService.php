<?php

declare(strict_types=1);

namespace App\Service\Bulk;

use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Factory\Exception\Client424FailedDependencyExceptionFactory;
use App\Helper\CypherHelper;
use App\Helper\CypherRowHelper;
use App\Security\AccessChecker;
use App\Security\AuthProvider;
use App\Service\ElementAccessGuardService;
use App\Service\ElementManager;
use App\Service\ElementTypeService;
use App\Service\RequestContentService;
use App\Service\ResponsePreferenceService;
use App\Type\AccessType;
use App\Type\Bulk\BulkLine;
use App\Type\Bulk\BulkMethod;
use App\Type\Bulk\BulkRequest;
use App\Type\Response\NdjsonResponse;
use App\Type\Uuid;
use Laudis\Neo4j\Databags\Statement;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;

/**
 * Handles `POST /` and `POST /<id>` with an NDJSON body. Lines are processed by phase, not in the order of the body:
 * new nodes, new relations, updates, deletions; each phase in chunks, each chunk in one Neo4j transaction.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
class BulkRequestService
{
    public const int CHUNK_SIZE = 1000;
    // as long as a request can run at most, see `max_execution_time`
    public const int REQUEST_LOCK_TTL_IN_MILLISECONDS = 900_000;

    private const string PREFERENCE_ORPHANS = 'orphans';
    private const string PREFERENCE_ORPHANS_REJECT = 'reject';

    public function __construct(
        private AuthProvider $authProvider,
        private ElementManager $elementManager,
        private ElementTypeService $elementTypeService,
        private ElementAccessGuardService $elementAccessGuardService,
        private AccessChecker $accessChecker,
        private RequestContentService $requestContentService,
        private BulkRequestParser $bulkRequestParser,
        private BulkCreationService $bulkCreationService,
        private BulkUpdateService $bulkUpdateService,
        private BulkDeletionService $bulkDeletionService,
        private BulkProblemService $bulkProblemService,
        private CypherEntityManager $cypherEntityManager,
        private LoggerInterface $logger,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
        private Client403ForbiddenExceptionFactory $client403ForbiddenExceptionFactory,
        private Client404NotFoundExceptionFactory $client404NotFoundExceptionFactory,
        private Client424FailedDependencyExceptionFactory $client424FailedDependencyExceptionFactory,
    ) {
    }

    /**
     * @param Uuid|null $parentId owner of new nodes for `POST /<id>`, null for `POST /`
     */
    public function handle(Request $request, ?Uuid $parentId): NdjsonResponse
    {
        foreach (['If-Match', 'If-None-Match'] as $header) {
            if ($request->headers->has($header)) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("The header '%s' is not supported by bulk requests, use the endpoints of single elements for conditional requests.", $header));
            }
        }
        $userId = $this->authProvider->getUserId();
        $this->assertMayUse($userId, $parentId);

        $preferences = ResponsePreferenceService::parse(implode(',', $request->headers->all('Prefer')));
        $rejectOrphans = self::PREFERENCE_ORPHANS_REJECT === ($preferences[self::PREFERENCE_ORPHANS] ?? null);
        $bulkRequest = new BulkRequest($this->requestContentService->getContent($request), $userId, $parentId, $rejectOrphans);
        $lines = $this->bulkRequestParser->parse($bulkRequest->body);
        if (null !== $parentId) {
            $this->restrictToChildren($bulkRequest, $parentId, $lines);
        }
        $this->process($bulkRequest, $lines);
        $this->log($lines);

        $response = new NdjsonResponse(array_map(static fn (BulkLine $line): array => $line->toResult(), $lines));
        if ($rejectOrphans) {
            $response->headers->set('Preference-Applied', sprintf('%s=%s', self::PREFERENCE_ORPHANS, self::PREFERENCE_ORPHANS_REJECT));
        }

        return $response;
    }

    /**
     * What rejects the whole request.
     */
    private function assertMayUse(Uuid $userId, ?Uuid $parentId): void
    {
        if (null === $parentId) {
            if ($this->authProvider->isAnonymous() && null === $this->elementManager->getElement($userId)) {
                throw $this->client403ForbiddenExceptionFactory->createFromTemplate(sprintf('Anonymous user with id %s does not exist.', $userId->toString()));
            }

            return;
        }
        // a parent which can not be read answers 404; create access is checked for the lines which create something
        $this->elementAccessGuardService->assertHasAccessToElement($userId, $parentId, AccessType::READ);
        if (null === $this->elementTypeService->resolveNodeLabel($parentId)) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate('id', 'id of a node', 'id of a relation');
        }
    }

    /**
     * `POST /<id>` only creates nodes in the parent and only changes and deletes its direct children.
     *
     * @param list<BulkLine> $lines
     *
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     */
    private function restrictToChildren(BulkRequest $request, Uuid $parentId, array $lines): void
    {
        $targetIds = [];
        foreach ($lines as $line) {
            if ($line->isDone()) {
                continue;
            }
            if ($line->isRelationCreation()) {
                $this->bulkProblemService->failLine($line, $this->client400BadContentExceptionFactory->createFromDetail('Relations can only be created with POST /.'));
                continue;
            }
            if (BulkMethod::POST !== $line->method && null !== $line->id) {
                $targetIds[] = $line->id;
            }
        }

        $idsByLabel = [];
        foreach ($this->elementTypeService->resolveMany($targetIds) as $id => $resolved) {
            if (null !== $resolved && $resolved->isNode()) {
                $idsByLabel[$resolved->getType()][] = $id;
            }
        }
        $childIds = [];
        foreach ($idsByLabel as $label => $ids) {
            // searched from the child upwards, its owners are few while the parent can own very many nodes
            $result = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
                sprintf('UNWIND $ids AS id MATCH (child:%s {id: id}) WHERE EXISTS { MATCH (child)<-[:OWNS]-(owner) WHERE owner.id = $parentId } RETURN id', CypherHelper::escapeIdentifier($label)),
                ['parentId' => $parentId->toString(), 'ids' => $ids]
            ));
            foreach ($result as $row) {
                $childIds[CypherRowHelper::requireString($row->get('id'))] = true;
            }
        }

        foreach ($lines as $line) {
            if ($line->isDone() || BulkMethod::POST === $line->method || null === $line->id || isset($childIds[$line->id->toString()])) {
                continue;
            }
            // whoever can't read the element does not learn whether it exists
            $exception = $this->accessChecker->hasAccessToElement($request->userId, $line->id, AccessType::READ)
                ? $this->client400BadContentExceptionFactory->createFromDetail(sprintf("The element with id '%s' is not a direct child of the element with id '%s'.", $line->id->toString(), $parentId->toString()))
                : $this->client404NotFoundExceptionFactory->createFromTemplate();
            $this->bulkProblemService->failLine($line, $exception);
        }
    }

    /**
     * @param list<BulkLine> $lines
     */
    private function process(BulkRequest $request, array $lines): void
    {
        $nodes = [];
        $relations = [];
        $updates = [];
        $deletions = [];
        foreach ($lines as $line) {
            if (BulkMethod::DELETE === $line->method && null !== $line->id) {
                $request->deletedIds[$line->id->toString()] = true;
            }
            if ($line->isDone()) {
                if (BulkMethod::POST === $line->method && null !== $line->id && !$line->isRelationCreation()) {
                    $request->failedNodeIds[$line->id->toString()] = true;
                }
                continue;
            }
            match (true) {
                $line->isRelationCreation() => $relations[] = $line,
                BulkMethod::POST === $line->method => $nodes[] = $line,
                BulkMethod::DELETE === $line->method => $deletions[] = $line,
                default => $updates[] = $line,
            };
        }

        foreach (array_chunk($nodes, self::CHUNK_SIZE) as $chunk) {
            $this->bulkCreationService->createNodes($request, $chunk);
        }
        foreach (array_chunk($this->withoutFailedDependencies($request, $relations), self::CHUNK_SIZE) as $chunk) {
            $this->bulkCreationService->createRelations($request, $chunk);
        }
        foreach (array_chunk($updates, self::CHUNK_SIZE) as $chunk) {
            $this->bulkUpdateService->update($request, $chunk);
        }
        if ([] !== $deletions) {
            $this->bulkDeletionService->delete($request, $deletions);
        }
    }

    /**
     * @param list<BulkLine> $lines
     *
     * @return list<BulkLine>
     */
    private function withoutFailedDependencies(BulkRequest $request, array $lines): array
    {
        $remaining = [];
        foreach ($lines as $line) {
            foreach (['start' => $line->startId, 'end' => $line->endId] as $field => $id) {
                $key = (string) $id?->toString();
                if (isset($request->failedNodeIds[$key]) || isset($request->deletedIds[$key])) {
                    $reason = isset($request->deletedIds[$key]) ? 'is deleted by the same request' : 'could not be created';
                    $this->bulkProblemService->failLine($line, $this->client424FailedDependencyExceptionFactory->createFromDetail(sprintf("The element of '%s' %s.", $field, $reason)));
                    continue 2;
                }
            }
            $remaining[] = $line;
        }

        return $remaining;
    }

    /**
     * @param list<BulkLine> $lines
     */
    private function log(array $lines): void
    {
        $methods = [];
        $failed = 0;
        foreach ($lines as $line) {
            $method = null === $line->method ? 'invalid' : $line->method->value;
            $methods[$method] = ($methods[$method] ?? 0) + 1;
            $failed += $line->isFailed() ? 1 : 0;
        }
        $this->logger->info('Processed a bulk request.', ['lines' => count($lines), 'methods' => $methods, 'failed' => $failed]);
    }
}
