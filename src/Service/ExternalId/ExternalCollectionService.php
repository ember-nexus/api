<?php

declare(strict_types=1);

namespace App\Service\ExternalId;

use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Service\ElementAccessGuardService;
use App\Service\ElementManager;
use App\Service\ElementTypeService;
use App\Type\AccessType;
use App\Type\Uuid;

/**
 * External collections are the nodes which own the elements of one external data set.
 */
class ExternalCollectionService
{
    public const string LABEL = 'ExternalCollection';
    public const string ELEMENT_TYPE_PROPERTY = 'elementType';

    public function __construct(
        private ElementAccessGuardService $elementAccessGuardService,
        private ElementTypeService $elementTypeService,
        private ElementManager $elementManager,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
    ) {
    }

    /**
     * @return string the type of the elements of the collection
     */
    public function assertMayCreateIn(Uuid $userId, Uuid $collectionId): string
    {
        $this->elementAccessGuardService->assertHasAccessToElement($userId, $collectionId, AccessType::CREATE);
        $collection = self::LABEL === $this->elementTypeService->resolveNodeLabel($collectionId) ? $this->elementManager->getNode($collectionId) : null;
        $elementType = $collection?->getProperties()[self::ELEMENT_TYPE_PROPERTY] ?? null;
        if (!is_string($elementType)) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("The element with id '%s' is not an external collection.", $collectionId->toString()));
        }

        return $elementType;
    }

    /**
     * The type of a new element of a collection, clients may leave it out.
     */
    public function assertType(mixed $type, string $elementType): string
    {
        if (null !== $type && $type !== $elementType) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate('type', sprintf("'%s', the element type of the external collection", $elementType), $type);
        }

        return $elementType;
    }
}
