<?php

declare(strict_types=1);

namespace App\Controller\Element;

use App\Attribute\EndpointSupportsEtag;
use App\Contract\NodeElementInterface;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Helper\Regex;
use App\Security\AuthProvider;
use App\Service\DeletionService;
use App\Service\ElementAccessGuardService;
use App\Service\ElementFileDeletionService;
use App\Service\ElementManager;
use App\Service\Schema\BuiltInSchemaProvider;
use App\Service\Schema\TypeWriteLockService;
use App\Service\UploadService;
use App\Type\AccessType;
use App\Type\EtagType;
use App\Type\Response\NoContentResponse;
use App\Type\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;

class DeleteElementController extends AbstractController
{
    public function __construct(
        private ElementManager $elementManager,
        private AuthProvider $authProvider,
        private ElementAccessGuardService $elementAccessGuardService,
        private UploadService $uploadService,
        private ElementFileDeletionService $elementFileDeletionService,
        private DeletionService $deletionService,
        private BuiltInSchemaProvider $builtInSchemaProvider,
        private TypeWriteLockService $typeWriteLockService,
        private Client403ForbiddenExceptionFactory $client403ForbiddenExceptionFactory,
    ) {
    }

    #[Route(
        '/{id}',
        name: 'delete-element',
        requirements: [
            'id' => Regex::UUID_CONTROLLER,
        ],
        methods: ['DELETE']
    )]
    #[EndpointSupportsEtag(EtagType::ELEMENT)]
    public function deleteElement(string $id): NoContentResponse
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
        $fileOperations = $this->elementFileDeletionService->getFileOperationsForDeletionOfElement($element);

        // intentionally not clearing the FileCreationLockService/UploadLockService Redis lock for this element
        // here: both have short TTLs and are only held for a single request, so a lock surviving this deletion by
        // a few minutes at most is not worth the added complexity of reaching into Redis from the delete path
        $this->uploadService->deleteUploadsTargeting($elementId);
        $this->elementManager->flush();

        $this->deletionService->delete($element);

        $this->elementFileDeletionService->deleteFiles($fileOperations);

        return new NoContentResponse();
    }
}
