<?php

declare(strict_types=1);

namespace App\Controller\Element;

use App\Attribute\EndpointCorsHeaders;
use App\Attribute\EndpointRespectsElementLock;
use App\Attribute\EndpointSupportsEtag;
use App\Attribute\EndpointSupportsIdempotencyKey;
use App\Contract\NodeElementInterface;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Helper\Regex;
use App\Security\AuthProvider;
use App\Service\DescendantDeletionService;
use App\Service\ElementAccessGuardService;
use App\Service\ElementManager;
use App\Service\ResponsePreferenceService;
use App\Service\Schema\BuiltInSchemaProvider;
use App\Service\Schema\TypeWriteLockService;
use App\Type\AccessType;
use App\Type\EtagType;
use App\Type\Response\NoContentResponse;
use App\Type\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

class DeleteElementController extends AbstractController
{
    /**
     * `Prefer: orphans=reject` rejects a deletion which would take the owner from any other element.
     */
    private const string PREFERENCE_ORPHANS = 'orphans';
    private const string PREFERENCE_ORPHANS_REJECT = 'reject';

    public function __construct(
        private ElementManager $elementManager,
        private AuthProvider $authProvider,
        private ElementAccessGuardService $elementAccessGuardService,
        private DescendantDeletionService $descendantDeletionService,
        private BuiltInSchemaProvider $builtInSchemaProvider,
        private TypeWriteLockService $typeWriteLockService,
        private Client403ForbiddenExceptionFactory $client403ForbiddenExceptionFactory,
        private Client409ConflictExceptionFactory $client409ConflictExceptionFactory,
    ) {
    }

    #[EndpointCorsHeaders(requestHeaders: ['Prefer'], exposedHeaders: ['Preference-Applied'])]
    #[EndpointRespectsElementLock]
    #[EndpointSupportsIdempotencyKey]
    #[Route(
        '/{id}',
        name: 'delete-element',
        requirements: [
            'id' => Regex::ELEMENT_ID_CONTROLLER,
        ],
        methods: ['DELETE']
    )]
    #[EndpointSupportsEtag(EtagType::ELEMENT)]
    public function deleteElement(string $id, Request $request): NoContentResponse
    {
        $elementId = Uuid::fromString($id);
        $userId = $this->authProvider->getUserId();

        $this->elementAccessGuardService->assertHasAccessToElement($userId, $elementId, AccessType::DELETE);

        $element = $this->elementManager->getElementOrFail($elementId);
        $type = (string) ($element instanceof NodeElementInterface ? $element->getLabel() : $element->getType());
        if ($this->builtInSchemaProvider->isManagedType($type)) {
            throw $this->client403ForbiddenExceptionFactory->createFromTemplate(sprintf("Elements of the type '%s' can't be deleted with the generic element endpoints.", $type));
        }
        $this->typeWriteLockService->assertNotLocked($type);
        // what may lose its owner: the children of a node, or the end node of the last `OWNS` relation to it
        $orphanCandidates = [];
        if ($element instanceof NodeElementInterface) {
            $orphanCandidates = $this->descendantDeletionService->getChildIds($elementId);
            if ([] !== $orphanCandidates) {
                $this->descendantDeletionService->assertContentCanBeDeleted($elementId);
            }
        } elseif ('OWNS' === $type) {
            $endId = $element->getEnd();
            if (null !== $endId && $this->descendantDeletionService->isLastOwnership($elementId, $endId)) {
                // delete access to the start node is enough to delete the relation, and passes on to the end node; users
                // who may only hand out access to the end node must not delete it this way
                $this->descendantDeletionService->assertContentCanBeDeleted($endId, 'Removing the last ownership of an element requires delete access to it without any condition.');
                $orphanCandidates = [$endId->toString()];
            }
        }

        $preferences = ResponsePreferenceService::parse(implode(',', $request->headers->all('Prefer')));
        $rejectOrphans = self::PREFERENCE_ORPHANS_REJECT === ($preferences[self::PREFERENCE_ORPHANS] ?? null);
        // the candidate of a relation is only one if nothing else owns it, the children of a node have to be checked
        if ($rejectOrphans && [] !== $orphanCandidates && (!$element instanceof NodeElementInterface || $this->descendantDeletionService->wouldAnyLoseItsOwner($elementId, $orphanCandidates))) {
            throw $this->client409ConflictExceptionFactory->createFromDetail('The deletion would leave elements without an owner, which the preference "orphans=reject" forbids.');
        }

        // intentionally not clearing the FileCreationLockService/UploadLockService Redis lock for this element
        // here: both have short TTLs and are only held for a single request, so a lock surviving this deletion by
        // a few minutes at most is not worth the added complexity of reaching into Redis from the delete path
        $this->descendantDeletionService->deleteElement($element);
        // only after the element was deleted: if that fails, its content must stay untouched
        $this->descendantDeletionService->scheduleDeletion($elementId, true, $orphanCandidates);

        $response = new NoContentResponse();
        if ($rejectOrphans) {
            $response->headers->set('Preference-Applied', sprintf('%s=%s', self::PREFERENCE_ORPHANS, self::PREFERENCE_ORPHANS_REJECT));
        }

        return $response;
    }
}
