<?php

declare(strict_types=1);

namespace App\Controller\WebDav;

use App\Attribute\EndpointSupportsEtag;
use App\Attribute\WebDavEndpoint;
use App\EventSystem\Controller\EventListener\WebDavPathControllerEventListener;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Security\AuthProvider;
use App\Service\ElementAccessGuardService;
use App\Service\ElementRequestLockService;
use App\Service\WebDav\WebDavDeletionService;
use App\Type\AccessType;
use App\Type\EtagType;
use App\Type\Response\NoContentResponse;
use App\Type\WebDav\WebDavNodeKind;
use App\Type\WebDav\WebDavResolvedPath;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

class DeleteWebDavController extends AbstractController
{
    public function __construct(
        private AuthProvider $authProvider,
        private ElementAccessGuardService $elementAccessGuardService,
        private ElementRequestLockService $elementRequestLockService,
        private WebDavDeletionService $webDavDeletionService,
        private Client403ForbiddenExceptionFactory $client403ForbiddenExceptionFactory,
        private Client409ConflictExceptionFactory $client409ConflictExceptionFactory,
    ) {
    }

    #[Route(
        '/webdav/{path}',
        name: 'delete-webdav',
        requirements: [
            'path' => '.+',
        ],
        methods: ['DELETE']
    )]
    #[WebDavEndpoint]
    #[EndpointSupportsEtag(EtagType::FILE)]
    public function deleteWebDav(Request $request): NoContentResponse
    {
        /** @var WebDavResolvedPath $path */
        $path = $request->attributes->get(WebDavPathControllerEventListener::ATTRIBUTE_PATH);
        $target = $path->getLastElement();
        if (null === $target) {
            throw $this->client403ForbiddenExceptionFactory->createFromTemplate("The root of a WebDAV path can't be deleted.");
        }

        // an implicit file only loses its binary; everything else removes elements
        $accessType = WebDavNodeKind::IMPLICIT_FILE === $target->kind || WebDavNodeKind::IMPLICIT_FOLDER === $target->kind
            ? AccessType::UPDATE
            : AccessType::DELETE;
        $this->elementAccessGuardService->assertHasAccessToElement($this->authProvider->getUserId(), $target->id, $accessType);

        $lockToken = $this->elementRequestLockService->acquire($target->id);
        if (null === $lockToken) {
            throw $this->client409ConflictExceptionFactory->createFromDetail(sprintf("Another request is currently modifying the element with id '%s', please retry once it has finished.", $target->id->toString()));
        }
        try {
            $this->webDavDeletionService->delete($target->id, $target->kind);
        } finally {
            $this->elementRequestLockService->release($target->id, $lockToken);
        }

        return new NoContentResponse();
    }
}
