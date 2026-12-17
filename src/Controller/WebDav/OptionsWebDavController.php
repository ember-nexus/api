<?php

declare(strict_types=1);

namespace App\Controller\WebDav;

use App\Attribute\EndpointCorsHeaders;
use App\Attribute\EndpointWithoutAuthentication;
use App\Type\Response\NoContentResponse;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * OPTIONS (RFC 4918, sections 9.1 and 10.1), which WebDAV clients send to find out whether a URL is a WebDAV resource:
 * `DAV: 1, 2, 3` announces the basic methods of class 1, locking (class 2) and RFC 4918 instead of RFC 2518 (class 3), the `Allow` header lists the methods, see
 * AllowHeaderResponseEventListener.
 *
 * The answer is the same for every path below `/webdav/`: neither the token nor the path are looked at, so that clients
 * may ask before they authenticate, and nothing about the existence of elements is revealed. `/webdav` itself is not a
 * resource, its only method is `OPTIONS`.
 *
 * Preflight requests of browsers don't arrive here, see CorsPreflightRequestEventListener.
 */
class OptionsWebDavController extends AbstractController
{
    public const string METHOD = 'OPTIONS';

    public const string COMPLIANCE_CLASSES = '1, 2, 3';

    #[Route(
        '/webdav/{path}',
        name: 'options-webdav',
        requirements: [
            'path' => '.+',
        ],
        methods: [self::METHOD]
    )]
    #[Route('/webdav', name: 'options-webdav-prefix', methods: [self::METHOD])]
    #[Route('/webdav/', name: 'options-webdav-prefix-slash', methods: [self::METHOD])]
    #[EndpointCorsHeaders(exposedHeaders: ['DAV'])]
    #[EndpointWithoutAuthentication]
    public function optionsWebDav(): NoContentResponse
    {
        $response = new NoContentResponse();
        $response->headers->set('DAV', self::COMPLIANCE_CLASSES);

        return $response;
    }
}
