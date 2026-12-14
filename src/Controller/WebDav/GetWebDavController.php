<?php

declare(strict_types=1);

namespace App\Controller\WebDav;

use App\Attribute\EndpointCorsHeaders;
use App\Attribute\EndpointSupportsEtag;
use App\Attribute\WebDavEndpoint;
use App\EventSystem\Controller\EventListener\WebDavPathControllerEventListener;
use App\Factory\Exception\Client405MethodNotAllowedExceptionFactory;
use App\Service\ElementFileResponseService;
use App\Service\ElementManager;
use App\Type\EtagType;
use App\Type\Response\BinaryStreamResponse;
use App\Type\WebDav\WebDavResolvedPath;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

class GetWebDavController extends AbstractController
{
    public function __construct(
        private ElementManager $elementManager,
        private ElementFileResponseService $elementFileResponseService,
        private Client405MethodNotAllowedExceptionFactory $client405MethodNotAllowedExceptionFactory,
    ) {
    }

    #[EndpointCorsHeaders(
        requestHeaders: ['Range', 'If-Range'],
        exposedHeaders: ['Accept-Ranges', 'Content-Disposition', 'Content-Range', 'Repr-Digest'],
    )]
    #[Route(
        '/webdav/{path}',
        name: 'get-webdav',
        requirements: [
            'path' => '.+',
        ],
        methods: ['GET']
    )]
    #[WebDavEndpoint]
    #[EndpointSupportsEtag(EtagType::FILE)]
    public function getWebDav(Request $request): BinaryStreamResponse
    {
        /** @var WebDavResolvedPath $path */
        $path = $request->attributes->get(WebDavPathControllerEventListener::ATTRIBUTE_PATH);
        $target = $path->getLastElement();
        if ($path->isCollection() || null === $target) {
            throw $this->client405MethodNotAllowedExceptionFactory->createFromTemplate()->setHeaders(['Allow' => 'DELETE, OPTIONS']);
        }

        $element = $this->elementManager->getElementOrFail($target->id);

        // the file is named like in the WebDAV tree
        return $this->elementFileResponseService->createResponse($element, $request, $target->segment);
    }
}
