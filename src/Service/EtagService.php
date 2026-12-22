<?php

declare(strict_types=1);

namespace App\Service;

use App\EventSystem\ElementPropertyReturn\EventListener\SchemaElementPropertyReturnEventListener;
use App\EventSystem\Etag\Event\ChildrenCollectionEtagEvent;
use App\EventSystem\Etag\Event\ElementEtagEvent;
use App\EventSystem\Etag\Event\FileEtagEvent;
use App\EventSystem\Etag\Event\IndexCollectionEtagEvent;
use App\EventSystem\Etag\Event\MigrationCollectionEtagEvent;
use App\EventSystem\Etag\Event\ParentsCollectionEtagEvent;
use App\EventSystem\Etag\Event\RelatedCollectionEtagEvent;
use App\EventSystem\Etag\Event\SchemaCollectionEtagEvent;
use App\EventSystem\Etag\Event\SchemaRevisionsCollectionEtagEvent;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Security\AuthProvider;
use App\Service\Rendition\RenditionService;
use App\Service\Schema\BuiltInSchemaProvider;
use App\Service\Schema\SchemaService;
use App\Service\Worker\WorkerService;
use App\Type\AccessType;
use App\Type\Etag;
use App\Type\EtagType;
use App\Type\Uuid;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Exception;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;

class EtagService
{
    /** the name which is appended to ETags of the reduced view of schema related nodes, `abc-min` */
    public const string VARIANT_REDUCED_VIEW = 'min';

    /**
     * Maximum number of entity tags a client may list in one If-Match or If-None-Match header.
     */
    public const int MAX_ETAGS_PER_HEADER = 5;

    /**
     * Request attribute: the request target has no representation, so there is no ETag to calculate.
     */
    public const string ATTRIBUTE_WITHOUT_REPRESENTATION = '_etagWithoutRepresentation';

    /**
     * Request attribute: the access which the endpoint needs, if it differs from the one of its method and ETag type.
     */
    public const string ATTRIBUTE_ACCESS_TYPE = '_etagAccessType';

    private ?Etag $currentRequestEtag = null;
    private ?Request $currentRequest = null;
    private ?EtagType $currentEtagType = null;
    private bool $viewDependsOnToken = false;

    public function __construct(
        private EventDispatcherInterface $eventDispatcher,
        private AuthProvider $authProvider,
        private ElementAccessGuardService $elementAccessGuardService,
        private SchemaService $schemaService,
        private ResponsePreferenceService $responsePreferenceService,
        private ElementTypeService $elementTypeService,
        private CapabilityService $capabilityService,
        private WorkerService $workerService,
        private RenditionService $renditionService,
        private ElementManager $elementManager,
        private Client404NotFoundExceptionFactory $client404NotFoundExceptionFactory,
    ) {
    }

    /**
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     * @SuppressWarnings("PHPMD.NPathComplexity")
     */
    public function setCurrentRequestEtagFromRequestAndEtagType(Request $request, EtagType $etagType): static
    {
        $this->currentRequest = $request;
        $this->currentEtagType = $etagType;
        $this->viewDependsOnToken = false;
        $schemaType = $request->attributes->has('type') ? $request->attributes->getString('type') : null;
        $label = null;
        if ($request->attributes->getBoolean(self::ATTRIBUTE_WITHOUT_REPRESENTATION)) {
            $this->currentRequestEtag = null;

            return $this;
        }
        if (EtagType::RENDITION === $etagType) {
            $this->currentRequestEtag = $this->getRenditionEtag($request);

            return $this;
        }
        if (EtagType::INDEX_COLLECTION === $etagType) {
            $event = new IndexCollectionEtagEvent($this->authProvider->getUserId());
        } elseif (EtagType::SCHEMA_COLLECTION === $etagType) {
            $event = new SchemaCollectionEtagEvent();
            $label = BuiltInSchemaProvider::SCHEMA_LABEL;
        } elseif (EtagType::MIGRATION_COLLECTION === $etagType) {
            $event = new MigrationCollectionEtagEvent();
            $label = BuiltInSchemaProvider::MIGRATION_LABEL;
        } elseif (EtagType::SCHEMA_REVISIONS_COLLECTION === $etagType) {
            $event = new SchemaRevisionsCollectionEtagEvent($this->schemaService->getIdOrFail(is_string($schemaType) ? $schemaType : throw new Exception('Route should have attribute type.'), create: false));
            $label = BuiltInSchemaProvider::SCHEMA_REVISION_LABEL;
        } else {
            if (EtagType::SCHEMA === $etagType) {
                // the schema of a type, its view is reduced to what the token may see, instead of denying access; the
                // schema is only read, types without schema node have no current representation
                $requestId = $this->schemaService->getStored(is_string($schemaType) ? $schemaType : throw new Exception('Route should have attribute type.'))?->getId();
                $label = BuiltInSchemaProvider::SCHEMA_LABEL;
                if (null === $requestId) {
                    $this->currentRequestEtag = null;

                    return $this;
                }
            } elseif (EtagType::WORKER === $etagType) {
                // workers are guarded by the capability `worker.define` of their endpoints, not by element access; a
                // worker which does not exist yet (PUT /worker/<id or name>) has no current representation
                $requestId = $request->attributes->has('idOrName') ? $this->workerService->find($request->attributes->getString('idOrName'))?->id : null;
                if (null === $requestId) {
                    $this->currentRequestEtag = null;

                    return $this;
                }
            } elseif (EtagType::MIGRATION === $etagType) {
                // migrations are guarded by the capability `schema.manage` of their endpoints, not by element access;
                // other elements are not found, like the controllers answer
                $requestId = Uuid::fromString($request->attributes->getString('id'));
                $label = BuiltInSchemaProvider::MIGRATION_LABEL;
                if (BuiltInSchemaProvider::MIGRATION_LABEL !== $this->elementTypeService->resolveNodeLabel($requestId)) {
                    throw $this->client404NotFoundExceptionFactory->createFromTemplate();
                }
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
                if (EtagType::ELEMENT === $etagType) {
                    $label = $this->elementTypeService->resolveNodeLabel($requestId);
                }
            }
            switch ($etagType) {
                case EtagType::ELEMENT:
                case EtagType::SCHEMA:
                case EtagType::MIGRATION:
                case EtagType::WORKER:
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
                default:
                    throw new Exception('Etag type is not supported here.');
            }
        }

        $this->eventDispatcher->dispatch($event);
        $this->currentRequestEtag = $this->addVariants($event->getEtag(), $this->isReducedViewApplied($request, $label));

        return $this;
    }

    /**
     * The hash of the rendition is its ETag; the user needs read access to the element, like the controller.
     */
    private function getRenditionEtag(Request $request): ?Etag
    {
        $elementId = Uuid::fromString($request->attributes->getString('id'));
        $this->elementAccessGuardService->assertHasAccessToElement($this->authProvider->getUserId(), $elementId, AccessType::READ);
        $element = $this->elementManager->getElement($elementId);
        if (null === $element) {
            return null;
        }
        /** @psalm-suppress MixedAssignment */
        $hash = $this->renditionService->getRenditionMetadata($element, $request->attributes->getString('name'))['hash'] ?? null;

        return is_string($hash) && '' !== $hash ? new Etag($hash) : null;
    }

    /**
     * Calculates the ETag of the request again, e.g. after the controller changed the element and answers with its new
     * representation.
     */
    public function refreshCurrentRequestEtag(): static
    {
        if (null === $this->currentRequest || null === $this->currentEtagType) {
            return $this;
        }

        return $this->setCurrentRequestEtagFromRequestAndEtagType($this->currentRequest, $this->currentEtagType);
    }

    /**
     * The view of schema related nodes depends on the capabilities of the token, which makes the response of the
     * same URL differ between tokens, see {@see SchemaElementPropertyReturnEventListener}.
     */
    private function isReducedViewApplied(Request $request, ?string $label): bool
    {
        $route = $request->attributes->get('_route');
        if (!is_string($route) || !in_array($route, SchemaElementPropertyReturnEventListener::FULL_VIEW_ROUTES, true) || !in_array($label, BuiltInSchemaProvider::MANAGED_LABELS, true)) {
            return false;
        }
        $this->viewDependsOnToken = true;

        return !$this->capabilityService->hasEffectiveCapability(EmberNexusConfiguration::CAPABILITY_SCHEMA_MANAGE);
    }

    /**
     * Whether the response of the request differs between tokens (the reduced view), caches must key it by the token.
     */
    public function doesViewDependOnToken(): bool
    {
        return $this->viewDependsOnToken;
    }

    private function getRequiredAccessType(Request $request, EtagType $etagType): AccessType
    {
        if (in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return AccessType::READ;
        }

        /** @psalm-suppress MixedAssignment */
        $accessType = $request->attributes->get(self::ATTRIBUTE_ACCESS_TYPE);
        if ($accessType instanceof AccessType) {
            return $accessType;
        }

        return match ($etagType) {
            EtagType::ELEMENT, EtagType::SCHEMA, EtagType::MIGRATION => 'DELETE' === $request->getMethod() ? AccessType::DELETE : AccessType::UPDATE,
            EtagType::FILE, EtagType::RENDITION => AccessType::UPDATE,
            EtagType::WORKER => 'DELETE' === $request->getMethod() ? AccessType::DELETE : AccessType::UPDATE,
            EtagType::CHILDREN_COLLECTION, EtagType::PARENTS_COLLECTION, EtagType::RELATED_COLLECTION, EtagType::INDEX_COLLECTION, EtagType::SCHEMA_COLLECTION, EtagType::SCHEMA_REVISIONS_COLLECTION, EtagType::MIGRATION_COLLECTION => throw new Exception(sprintf('Etag type %s does not support non-safe HTTP methods.', $etagType->value)),
        };
    }

    /**
     * Representations in other formats than the default one, e.g. with geometries as WKT, or with the reduced view
     * of schema related nodes have their own ETag: the names of the variants are appended in alphabetical order,
     * `abc-min-wkt`.
     */
    private function addVariants(?Etag $etag, bool $reducedView): ?Etag
    {
        $variants = $this->responsePreferenceService->getEtagVariants();
        if ($reducedView) {
            $variants[] = self::VARIANT_REDUCED_VIEW;
        }
        sort($variants);
        if (null === $etag || [] === $variants) {
            return $etag;
        }

        return new Etag(sprintf('%s-%s', $etag->getEtag(), implode('-', $variants)));
    }

    public function getCurrentRequestEtag(): ?Etag
    {
        return $this->currentRequestEtag;
    }
}
