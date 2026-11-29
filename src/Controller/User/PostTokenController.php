<?php

declare(strict_types=1);

namespace App\Controller\User;

use App\Attribute\EndpointWithoutAuthentication;
use App\Exception\Client400BadContentException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client401UnauthorizedExceptionFactory;
use App\Security\TokenGenerator;
use App\Service\CapabilityService;
use App\Service\RequestUtilService;
use App\Service\SecurityUtilService;
use App\Type\Response\JsonResponse;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

class PostTokenController extends AbstractController
{
    public function __construct(
        private TokenGenerator $tokenGenerator,
        private RequestUtilService $requestUtilService,
        private CapabilityService $capabilityService,
        private SecurityUtilService $securityUtilService,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
        private Client401UnauthorizedExceptionFactory $client401UnauthorizedExceptionFactory,
    ) {
    }

    #[Route(
        '/token',
        name: 'post-token',
        methods: ['POST']
    )]
    #[EndpointWithoutAuthentication]
    public function postToken(Request $request): JsonResponse
    {
        $body = $this->requestUtilService->getJsonBodyFromRequest($request);

        $this->requestUtilService->validateTypeFromBody('Token', $body);
        $uniqueUserIdentifier = $this->requestUtilService->getUniqueUserIdentifierFromBodyAndData($body);

        // the password is read first: a missing password must be reported the same way for known and unknown users
        $currentPassword = $this->requestUtilService->getStringFromBody('password', $body);

        $userElement = $this->securityUtilService->findUserByUniqueUserIdentifier($uniqueUserIdentifier, $currentPassword);
        $userId = $userElement->getId();
        if (null === $userId) {
            throw $this->client401UnauthorizedExceptionFactory->createFromTemplate();
        }

        $this->securityUtilService->validatePasswordMatches($userElement, $currentPassword);
        // the anonymous account is the identity of requests without token; a token for it would not be anonymous any more
        $this->securityUtilService->validateUserIsNotAnonymousUser($userId);

        $lifetimeInSeconds = $this->getLifetimeInSecondsFromBody($body);
        $data = $this->requestUtilService->getDataFromBody($body);
        $capabilities = [];
        if (array_key_exists('capabilities', $body)) {
            $capabilities = $this->capabilityService->validateRequestedTokenCapabilities($body['capabilities'], $userId);
        }
        $token = $this->tokenGenerator->createNewToken($userId, $data, $lifetimeInSeconds, $capabilities);

        return $this->createTokenResponse($token);
    }

    private function createTokenResponse(string $token): JsonResponse
    {
        return new JsonResponse(
            [
                'type' => '_TokenResponse',
                'token' => $token,
            ],
            201
        );
    }

    /**
     * @param array<string, mixed> $body
     *
     * @throws Client400BadContentException
     */
    private function getLifetimeInSecondsFromBody(array $body): ?int
    {
        if (!array_key_exists('lifetimeInSeconds', $body)) {
            return null;
        }
        $lifetimeInSeconds = $body['lifetimeInSeconds'];
        if (!is_int($lifetimeInSeconds)) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate('lifetimeInSeconds', 'int', $lifetimeInSeconds);
        }

        return $lifetimeInSeconds;
    }
}
