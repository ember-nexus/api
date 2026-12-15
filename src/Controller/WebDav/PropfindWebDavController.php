<?php

declare(strict_types=1);

namespace App\Controller\WebDav;

use App\Attribute\EndpointCorsHeaders;
use App\Attribute\WebDavEndpoint;
use App\EventSystem\Controller\EventListener\WebDavPathControllerEventListener;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Security\AuthProvider;
use App\Service\WebDav\WebDavPropfindRequestParser;
use App\Service\WebDav\WebDavPropfindResponseBuilder;
use App\Service\WebDav\WebDavPropfindService;
use App\Type\WebDav\WebDavResolvedPath;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

use function Safe\stream_get_contents;

class PropfindWebDavController extends AbstractController
{
    public const string METHOD = 'PROPFIND';

    public function __construct(
        private AuthProvider $authProvider,
        private WebDavPropfindRequestParser $webDavPropfindRequestParser,
        private WebDavPropfindService $webDavPropfindService,
        private WebDavPropfindResponseBuilder $webDavPropfindResponseBuilder,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
    ) {
    }

    #[EndpointCorsHeaders(requestHeaders: ['Depth'])]
    #[Route(
        '/webdav/{path}',
        name: 'propfind-webdav',
        requirements: [
            'path' => '.+',
        ],
        methods: [self::METHOD]
    )]
    #[WebDavEndpoint]
    public function propfindWebDav(Request $request): Response
    {
        $depth = $request->headers->get('Depth');
        if (null === $depth || 'infinity' === strtolower(trim($depth))) {
            // RFC 4918, section 9.1: a missing header means infinity
            return $this->createXmlResponse(Response::HTTP_FORBIDDEN, $this->webDavPropfindResponseBuilder->buildError('propfind-finite-depth'));
        }
        $depth = trim($depth);
        if ('0' !== $depth && '1' !== $depth) {
            throw $this->client400BadContentExceptionFactory->createFromDetail("Header 'Depth' must be '0', '1' or 'infinity'.");
        }

        /** @var WebDavResolvedPath $path */
        $path = $request->attributes->get(WebDavPathControllerEventListener::ATTRIBUTE_PATH);
        $propfindRequest = $this->webDavPropfindRequestParser->parse($this->readBody($request));
        $resources = $this->webDavPropfindService->collect($path, $this->authProvider->getUserId(), '1' === $depth);

        return $this->createXmlResponse(Response::HTTP_MULTI_STATUS, $this->webDavPropfindResponseBuilder->build($propfindRequest, $resources));
    }

    /**
     * Reads at most one byte more than allowed, so that large bodies are rejected without being held in memory.
     */
    private function readBody(Request $request): string
    {
        $contentLength = $request->headers->get('Content-Length');
        if (null !== $contentLength && ctype_digit($contentLength) && (int) $contentLength > WebDavPropfindRequestParser::MAX_BODY_BYTES) {
            throw $this->webDavPropfindRequestParser->createBodyTooLargeException();
        }
        $stream = $request->getContent(true);

        return stream_get_contents($stream, WebDavPropfindRequestParser::MAX_BODY_BYTES + 1);
    }

    private function createXmlResponse(int $status, string $content): Response
    {
        return new Response($content, $status, ['Content-Type' => 'application/xml; charset=utf-8']);
    }
}
