<?php

declare(strict_types=1);

namespace App\Service\ExternalId;

use App\Contract\NodeElementInterface;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Helper\ExternalIdPropertyHelper;
use App\Service\CreateElementFromRawDataService;
use App\Service\ElementManager;
use App\Service\RelationCreationGuardService;
use App\Service\RequestUtilService;
use App\Type\ExternalIdClaim;
use App\Type\RelationElement;
use App\Type\Uuid;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Creates the element of a `POST` request with the field `externalId`. New nodes are owned by their external
 * collection, whichever endpoint creates them.
 */
class ExternalElementCreationService
{
    public function __construct(
        private ExternalIdParser $externalIdParser,
        private ExternalIdService $externalIdService,
        private ExternalCollectionService $externalCollectionService,
        private ElementReferenceService $elementReferenceService,
        private RequestUtilService $requestUtilService,
        private RelationCreationGuardService $relationCreationGuardService,
        private CreateElementFromRawDataService $createElementFromRawDataService,
        private ElementManager $elementManager,
        private LoggerInterface $logger,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
    ) {
    }

    /**
     * @param array<string, mixed> $body     body of the request, which contains `externalId`
     * @param Uuid|null            $parentId the node of `POST /<id>`, which has to be the collection
     *
     * @return Uuid id of the new element
     */
    public function create(Uuid $userId, array $body, ?Uuid $parentId): Uuid
    {
        if (array_key_exists('id', $body)) {
            throw $this->client400BadContentExceptionFactory->createFromDetail("The fields 'id' and 'externalId' can't be combined.");
        }
        $externalId = $this->externalIdParser->parseObject($body['externalId'], 'externalId', $parentId);
        if (null !== $parentId && !$externalId->collection->equals($parentId)) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("The element with id '%s' is not the external collection of the external id, use POST /%s or POST /.", $parentId->toString(), $externalId->collection->toString()));
        }
        $elementType = $this->externalCollectionService->assertMayCreateIn($userId, $externalId->collection);
        $type = $this->externalCollectionService->assertType($body['type'] ?? null, $elementType);
        $data = $this->requestUtilService->getDataFromBody($body);
        $startId = array_key_exists('start', $body) ? $this->elementReferenceService->getFromBody('start', $body) : null;
        $endId = array_key_exists('end', $body) ? $this->elementReferenceService->getFromBody('end', $body) : null;
        $this->relationCreationGuardService->assertMayCreate($userId, $type, $startId, $endId);

        $claim = $this->externalIdService->claim([$externalId])[$externalId->toString()];
        if (null !== $claim->refusal) {
            throw $claim->refusal;
        }
        try {
            $elementId = $this->write($claim, $type, $startId, $endId, $data);
        } catch (Throwable $throwable) {
            $this->externalIdService->abort([$claim]);
            throw $throwable;
        }
        $this->externalIdService->complete([$claim]);
        $this->logger->info('Created an element with an external id.', ['externalId' => $externalId->toString(), 'elementId' => $elementId->toString()]);

        return $elementId;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function write(ExternalIdClaim $claim, string $type, ?Uuid $startId, ?Uuid $endId, array $data): Uuid
    {
        /** @var Uuid $elementId a successful claim has an id */
        $elementId = $claim->elementId;
        $element = $this->createElementFromRawDataService->createElementFromRawData($elementId, $type, $startId, $endId, $data);
        ExternalIdPropertyHelper::set($element, $claim->externalId);
        $this->elementManager->create($element);
        if ($element instanceof NodeElementInterface) {
            $this->elementManager->create((new RelationElement())
                ->setId(Uuid::generate())
                ->setType('OWNS')
                ->setStart($claim->externalId->collection)
                ->setEnd($elementId));
        }
        $this->elementManager->flush();

        return $elementId;
    }
}
