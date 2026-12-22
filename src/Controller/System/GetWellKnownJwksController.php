<?php

declare(strict_types=1);

namespace App\Controller\System;

use App\Attribute\EndpointWithoutAuthentication;
use App\Service\Jwt\JwtService;
use App\Type\Response\JsonResponse;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;

class GetWellKnownJwksController extends AbstractController
{
    public function __construct(
        private JwtService $jwtService,
    ) {
    }

    /**
     * The public keys which verify the JWTs of this instance, e.g. for services which receive a job token and want to
     * check it themselves. Public by design; the response holds public keys only.
     */
    #[Route(
        '/.well-known/jwks.json',
        name: 'get-well-known-jwks',
        methods: ['GET']
    )]
    #[EndpointWithoutAuthentication]
    public function getWellKnownJwks(): JsonResponse
    {
        return new JsonResponse($this->jwtService->getJwks(), headers: ['Cache-Control' => 'public, max-age=300']);
    }
}
