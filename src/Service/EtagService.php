<?php

declare(strict_types=1);

namespace App\Service;

use App\EventSystem\Etag\Event\ChildrenCollectionEtagEvent;
use App\EventSystem\Etag\Event\ElementEtagEvent;
use App\EventSystem\Etag\Event\FileEtagEvent;
use App\EventSystem\Etag\Event\IndexCollectionEtagEvent;
use App\EventSystem\Etag\Event\ParentsCollectionEtagEvent;
use App\EventSystem\Etag\Event\RelatedCollectionEtagEvent;
use App\Security\AuthProvider;
use App\Service\Schema\SchemaService;
use App\Type\AccessType;
use App\Type\Etag;
use App\Type\EtagType;
use App\Type\Uuid;
use Exception;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;

class EtagService
{
    private ?Etag $currentRequestEtag = null;

    public function __construct(
        private EventDispatcherInterface $eventDispatcher,
        private AuthProvider $authProvider,
        private ElementAccessGuardService $elementAccessGuardService,
        private SchemaService $schemaService,
    ) {
    }

    public function setCurrentRequestEtagFromRequestAndEtagType(Request $request, EtagType $etagType): static
    {
        if (EtagType::INDEX_COLLECTION === $etagType) {
            $event = new IndexCollectionEtagEvent($this->authProvider->getUserId());
        } else {
            $schemaType = $request->attributes->has('type') ? $request->attributes->getString('type') : null;
            if (EtagType::ELEMENT === $etagType && !$request->attributes->has('id') && is_string($schemaType)) {
                // the schema of a type, its view is reduced to what the token may see, instead of denying access
                $requestId = $this->schemaService->getIdOrFail($schemaType);
            } else {
                if (!$request->attributes->has('id')) {
                    throw new Exception('Route should have attribute id.');
                }
                $rawRequestId = $request->attributes->get('id');
                if (!is_string($rawRequestId)) {
                    throw new Exception(sprintf('Route attribute id should be string, got %s.', get_debug_type($rawRequestId)));
                }
                $requestId = Uuid::fromString($rawRequestId);
                // Conditional requests must not reveal whether an element exists or changed, so the user needs the same
                // access as the controller requires; answers exactly like the controller does without access.
                $this->elementAccessGuardService->assertHasAccessToElement($this->authProvider->getUserId(), $requestId, $this->getRequiredAccessType($request, $etagType));
            }
            switch ($etagType) {
                case EtagType::ELEMENT:
                    $event = new ElementEtagEvent($requestId);
                    break;
                case EtagType::CHILDREN_COLLECTION:
                    $event = new ChildrenCollectionEtagEvent($requestId);
                    break;
                case EtagType::PARENTS_COLLECTION:
                    $event = new ParentsCollectionEtagEvent($requestId);
                    break;
                case EtagType::RELATED_COLLECTION:
                    $event = new RelatedCollectionEtagEvent($requestId);
                    break;
                case EtagType::FILE:
                    $event = new FileEtagEvent($requestId);
                    break;
            }
        }

        $this->eventDispatcher->dispatch($event);
        $this->currentRequestEtag = $event->getEtag();

        return $this;
    }

    private function getRequiredAccessType(Request $request, EtagType $etagType): AccessType
    {
        if (in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return AccessType::READ;
        }

        return match ($etagType) {
            EtagType::ELEMENT => 'DELETE' === $request->getMethod() ? AccessType::DELETE : AccessType::UPDATE,
            EtagType::FILE => AccessType::UPDATE,
            EtagType::CHILDREN_COLLECTION, EtagType::PARENTS_COLLECTION, EtagType::RELATED_COLLECTION, EtagType::INDEX_COLLECTION => throw new Exception(sprintf('Etag type %s does not support non-safe HTTP methods.', $etagType->value)),
        };
    }

    public function getCurrentRequestEtag(): ?Etag
    {
        return $this->currentRequestEtag;
    }
}
