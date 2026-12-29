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
use App\Type\Response\BulkResponse;
use App\Type\Uuid;
use Laudis\Neo4j\Databags\Statement;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;
use Throwable;

/**
 * Handles `POST /` and `POST /<id>` with an NDJSON body. Lines are processed by phase, not in the order of the body:
 * new nodes, new relations, updates, deletions; each phase in chunks, each chunk in one Neo4j transaction.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
class BulkRequestService
{
    public const int CHUNK_SIZE = 1000;
    // the data of a chunk is held several times while it is written, so big lines have to be split into smaller chunks
    public const int CHUNK_BYTES = 4_194_304;
    // updates and deletions load the stored elements, whose size the request says nothing about
    public const int STORED_CHUNK_SIZE = 100;
    // request locks are refreshed before every chunk, so this only has to outlast the work on one chunk
    public const int REQUEST_LOCK_TTL_IN_MILLISECONDS = 300_000;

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
        private BulkExternalIdService $bulkExternalIdService,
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
    public function handle(Request $request, ?Uuid $parentId): BulkResponse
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
        $lines = $this->bulkRequestParser->parse($bulkRequest->body, $parentId);
        $this->bulkExternalIdService->resolveTargets($lines);
        if (null !== $parentId) {
            $this->restrictToChildren($bulkRequest, $parentId, $lines);
        }
        try {
            $this->bulkExternalIdService->claim($bulkRequest, $lines);
            $this->bulkExternalIdService->resolveEnds($lines);
            $this->process($bulkRequest, $lines);
        } finally {
            $this->bulkExternalIdService->finish($lines);
        }
        $this->log($lines);

        $response = new BulkResponse($lines);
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
            if ($line->isDone()) {
                if (BulkMethod::POST === $line->method && null !== $line->id && !$line->isRelationCreation()) {
                    $request->failedNodeIds[$line->id->toString()] = true;
                }
                continue;
            }
            if (BulkMethod::DELETE === $line->method && null !== $line->id) {
                $request->deletedIds[$line->id->toString()] = true;
            }
            match (true) {
                $line->isRelationCreation() => $relations[] = $line,
                BulkMethod::POST === $line->method => $nodes[] = $line,
                BulkMethod::DELETE === $line->method => $deletions[] = $line,
                default => $updates[] = $line,
            };
        }

        foreach ($this->chunk($nodes) as $chunk) {
            $this->bulkExternalIdService->refresh($lines);
            $this->bulkCreationService->createNodes($request, $chunk);
            $this->bulkExternalIdService->finish($chunk);
        }
        foreach ($this->chunk($this->withoutFailedDependencies($request, $relations)) as $chunk) {
            $this->bulkExternalIdService->refresh($lines);
            $this->bulkCreationService->createRelations($request, $chunk);
            $this->bulkExternalIdService->finish($chunk);
        }
        foreach ($this->chunk($updates, self::STORED_CHUNK_SIZE) as $chunk) {
            $this->bulkUpdateService->update($request, $chunk);
        }
        if ([] !== $deletions) {
            $this->bulkDeletionService->delete($request, $deletions);
        }
    }

    /**
     * @param list<BulkLine> $lines
     *
     * @return list<list<BulkLine>> chunks of at most $size lines and, unless a single line is bigger, CHUNK_BYTES
     */
    private function chunk(array $lines, int $size = self::CHUNK_SIZE): array
    {
        $chunks = [];
        $chunk = [];
        $bytes = 0;
        foreach ($lines as $line) {
            if ([] !== $chunk && (count($chunk) >= $size || $bytes + $line->length > self::CHUNK_BYTES)) {
                $chunks[] = $chunk;
                $chunk = [];
                $bytes = 0;
            }
            $chunk[] = $line;
            $bytes += $line->length;
        }
        if ([] !== $chunk) {
            $chunks[] = $chunk;
        }

        return $chunks;
    }

    /**
     * A relation fails if one of its nodes gets deleted, or could not be created and does not exist either: a creation
     * also fails if the node is there already, e.g. because a request is sent again.
     *
     * @param list<BulkLine> $lines
     *
     * @return list<BulkLine>
     */
    private function withoutFailedDependencies(BulkRequest $request, array $lines): array
    {
        $remaining = [];
        // a request which is sent again has many relations to the same nodes, each is looked up only once
        $exists = [];
        foreach ($lines as $line) {
            try {
                $this->assertDependencies($request, $line, $exists);
                $remaining[] = $line;
            } catch (Throwable $throwable) {
                $this->bulkProblemService->failLine($line, $throwable, 'The element was not written.');
            }
        }

        return $remaining;
    }

    /**
     * @param array<string, bool> $exists answers of earlier lines by element id
     */
    private function assertDependencies(BulkRequest $request, BulkLine $line, array &$exists): void
    {
        foreach (['start' => $line->startId, 'end' => $line->endId] as $field => $id) {
            if (null === $id) {
                continue;
            }
            if (isset($request->deletedIds[$id->toString()])) {
                throw $this->client424FailedDependencyExceptionFactory->createFromDetail(sprintf("The element of '%s' is deleted by the same request.", $field));
            }
            if (isset($request->failedNodeIds[$id->toString()]) && !($exists[$id->toString()] ??= $this->elementTypeService->elementExists($id))) {
                throw $this->client424FailedDependencyExceptionFactory->createFromDetail(sprintf("The element of '%s' could not be created.", $field));
            }
        }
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
