<?php

declare(strict_types=1);

namespace App\Controller\User;

use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Security\AuthProvider;
use App\Service\ElementResponseService;
use App\Type\Response\ElementResponse;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;

class GetTokenController extends AbstractController
{
    public function __construct(
        private ElementResponseService $elementResponseService,
        private AuthProvider $authProvider,
        private Client403ForbiddenExceptionFactory $client403ForbiddenExceptionFactory,
        private Server500LogicErrorExceptionFactory $server500LogicErrorExceptionFactory,
    ) {
    }

    #[Route(
        '/token',
        name: 'get-token',
        methods: ['GET']
    )]
    public function getToken(): ElementResponse
    {
        // job tokens are no token elements
        if ($this->authProvider->isAnonymous() || null !== $this->authProvider->getJobScope()) {
            throw $this->client403ForbiddenExceptionFactory->createFromTemplate();
        }

        $tokenId = $this->authProvider->getTokenId();

        if (!$tokenId) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate('Token uuid should not be null.');
        }

        return $this->elementResponseService->buildElementResponseFromId($tokenId);
    }
}
