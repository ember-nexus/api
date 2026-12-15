<?php

declare(strict_types=1);

namespace App\Controller\WebDav;

use App\Attribute\EndpointCorsHeaders;
use App\Attribute\WebDavEndpoint;
use App\EventSystem\Controller\EventListener\WebDavPathControllerEventListener;
use App\Security\AuthProvider;
use App\Service\ElementAccessGuardService;
use App\Service\WebDav\WebDavPathService;
use App\Service\WebDav\WebDavProppatchRequestParser;
use App\Service\WebDav\WebDavProppatchResponseBuilder;
use App\Service\WebDav\WebDavXmlBodyReader;
use App\Type\AccessType;
use App\Type\WebDav\WebDavResolvedPath;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * PROPPATCH changes nothing yet: the server has no dead properties and its live properties are protected, see
 * WebDavProppatchResponseBuilder. The endpoint exists so that clients which send it (to set modification dates after an
 * upload, for example) get an answer which they understand instead of a missing method.
 */
class ProppatchWebDavController extends AbstractController
{
    public const string METHOD = 'PROPPATCH';

    public function __construct(
        private AuthProvider $authProvider,
        private ElementAccessGuardService $elementAccessGuardService,
        private WebDavXmlBodyReader $webDavXmlBodyReader,
        private WebDavProppatchRequestParser $webDavProppatchRequestParser,
        private WebDavProppatchResponseBuilder $webDavProppatchResponseBuilder,
    ) {
    }

    #[EndpointCorsHeaders]
    #[Route(
        '/webdav/{path}',
        name: 'proppatch-webdav',
        requirements: [
            'path' => '.+',
        ],
        methods: [self::METHOD]
    )]
    #[WebDavEndpoint]
    public function proppatchWebDav(Request $request): Response
    {
        /** @var WebDavResolvedPath $path */
        $path = $request->attributes->get(WebDavPathControllerEventListener::ATTRIBUTE_PATH);
        $this->elementAccessGuardService->assertHasAccessToElement($this->authProvider->getUserId(), $path->getLastId(), AccessType::UPDATE);
        $proppatchRequest = $this->webDavProppatchRequestParser->parse($this->webDavXmlBodyReader->readBody($request, self::METHOD));
        $href = '/'.ltrim(WebDavPathService::DEFAULT_URL_PREFIX, '/').'/'.$path->getPath();

        return new Response(
            $this->webDavProppatchResponseBuilder->build($proppatchRequest, $href),
            Response::HTTP_MULTI_STATUS,
            ['Content-Type' => 'application/xml; charset=utf-8']
        );
    }
}
