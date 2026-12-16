<?php

declare(strict_types=1);

namespace App\Service\WebDav;

use App\Controller\WebDav\CopyWebDavController;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Server502BadGatewayExceptionFactory;
use App\Type\WebDav\WebDavDestination;
use Symfony\Component\HttpFoundation\Request;

use function parse_url;

/**
 * Reads the headers `Destination`, `Overwrite` and `Depth` (RFC 4918, sections 10.2, 10.3 and 10.6).
 */
class WebDavDestinationParser
{
    private const array DEFAULT_PORTS = [80, 443];

    public function __construct(
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
        private Server502BadGatewayExceptionFactory $server502BadGatewayExceptionFactory,
    ) {
    }

    public function parse(Request $request): WebDavDestination
    {
        $overwrite = strtoupper(trim((string) $request->headers->get('Overwrite', 'T')));
        if ('T' !== $overwrite && 'F' !== $overwrite) {
            throw $this->client400BadContentExceptionFactory->createFromDetail("Header 'Overwrite' has to be 'T' or 'F'.");
        }
        $depth = $request->headers->get('Depth');

        return new WebDavDestination(
            $this->parseDestination($request),
            'T' === $overwrite,
            null === $depth ? null : strtolower(trim($depth)),
        );
    }

    private function parseDestination(Request $request): string
    {
        $destination = trim((string) $request->headers->get('Destination'));
        if ('' === $destination) {
            throw $this->client400BadContentExceptionFactory->createFromDetail("Header 'Destination' is required.");
        }
        $invalid = "Header 'Destination' has to be an absolute URL or an absolute path, without query and fragment.";
        if (str_contains($destination, '?') || str_contains($destination, '#')) {
            throw $this->client400BadContentExceptionFactory->createFromDetail($invalid);
        }
        if (str_starts_with($destination, '/')) {
            $path = $destination;
        } else {
            // KDE clients send the scheme of their URL, `webdav://` or `webdavs://`
            // the path is cut out of the raw value, so that it stays exactly as the client encoded it
            if (1 !== \Safe\preg_match('#^(?:https?|webdavs?|davs?)://[^/]+#i', $destination, $matches) || !isset($matches[0])) {
                throw $this->client400BadContentExceptionFactory->createFromDetail($invalid);
            }
            $this->assertSameServer($request, $matches[0]);
            $path = substr($destination, strlen($matches[0]));
        }
        $prefix = $request->getBaseUrl().WebDavPathService::DEFAULT_URL_PREFIX.'/';
        if (!str_starts_with($path, $prefix) || strlen($path) === strlen($prefix)) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("Header 'Destination' has to point to a path below '%s'.", $prefix));
        }

        return substr($path, strlen($prefix));
    }

    private function assertSameServer(Request $request, string $origin): void
    {
        // not the Safe variant, which would answer a malformed URL with 500
        // @phpstan-ignore theCodingMachineSafe.function
        $parts = parse_url((string) strstr($origin, '//'));
        if (false === $parts) {
            throw $this->client400BadContentExceptionFactory->createFromDetail("Header 'Destination' is not a valid URL.");
        }
        $port = $parts['port'] ?? null;
        $requestPort = (int) $request->getPort();
        // a proxy which terminates TLS in front of the API changes the scheme and with it the default port
        $samePort = null === $port
            ? in_array($requestPort, self::DEFAULT_PORTS, true)
            : $port === $requestPort || (in_array($port, self::DEFAULT_PORTS, true) && in_array($requestPort, self::DEFAULT_PORTS, true));
        if (strtolower($parts['host'] ?? '') !== strtolower($request->getHost()) || !$samePort) {
            throw $this->server502BadGatewayExceptionFactory->createFromDetail(sprintf("Header 'Destination' points to another server, elements can only be %s within this one.", $request->isMethod(CopyWebDavController::METHOD) ? 'copied' : 'moved'));
        }
    }
}
