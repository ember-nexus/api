<?php

declare(strict_types=1);

namespace App\Tests\MetaTests\Cors;

use App\Service\CorsService;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;
use Symfony\Component\Routing\Attribute\Route;

use function Safe\file_get_contents;
use function Safe\preg_match_all;
use function Safe\realpath;

/**
 * Browsers only hand headers to scripts which are CORS-safelisted or listed in `Access-Control-Expose-Headers`, and
 * only send headers in cross-origin requests which are listed in `Access-Control-Allow-Headers`. Every header which
 * the API sends or reads has to be whitelisted, otherwise it silently does not work in browsers.
 *
 * Both directions are checked without a running service:
 * - response headers: every recorded response (tests/Recordings) lists its non-safelisted headers in its own
 *   `Access-Control-Expose-Headers`, so the whitelist can not drift from what is really sent;
 * - request headers: every header which the source code reads from a request is allowed by at least one endpoint.
 */
class CorsHeadersTest extends TestCase
{
    private const string RECORDINGS_ROOT = __DIR__.'/../../Recordings';
    private const string SOURCE_ROOT = __DIR__.'/../../../src';

    /**
     * Response headers which are readable by scripts without being exposed.
     * https://fetch.spec.whatwg.org/#cors-safelisted-response-header-name.
     *
     * @var list<string>
     */
    private const array SAFELISTED_RESPONSE_HEADERS = ['cache-control', 'content-language', 'content-length', 'content-type', 'expires', 'last-modified', 'pragma'];

    /**
     * Response headers which are of no use for scripts, e.g. because they belong to the connection or are for humans.
     *
     * @var list<string>
     */
    private const array IRRELEVANT_RESPONSE_HEADERS = ['date', 'vary', 'allow', 'transfer-encoding', 'connection', 'content-encoding', 'x-powered-by', 'x-content-type-options', 'content-security-policy'];

    /**
     * Request headers which browsers set on their own and which scripts can not set, so they never need to be allowed.
     * https://fetch.spec.whatwg.org/#forbidden-request-header.
     *
     * @var list<string>
     */
    private const array FORBIDDEN_REQUEST_HEADERS = ['content-length', 'host', 'origin', 'accept-encoding', 'cookie', 'access-control-request-method', 'access-control-request-headers'];

    /**
     * Headers which the source code reads from responses of other components instead of from requests.
     *
     * @var list<string>
     */
    private const array SERVER_ONLY_HEADERS = ['allow'];

    /**
     * @return array<string, array{string}>
     */
    public static function responseHeaderRecordingProvider(): array
    {
        $root = realpath(self::RECORDINGS_ROOT);
        $recordings = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file instanceof SplFileInfo || !str_ends_with($file->getFilename(), 'header.txt')) {
                continue;
            }
            $recordings[substr($file->getPathname(), strlen($root) + 1)] = [$file->getPathname()];
        }
        ksort($recordings);

        return $recordings;
    }

    /**
     * @return array<string, list<string>> values by lowercase header name
     */
    private function parseHeaders(string $content): array
    {
        $headers = [];
        foreach (explode("\n", $content) as $line) {
            if (!str_contains($line, ':')) {
                continue;
            }
            [$name, $value] = explode(':', $line, 2);
            $headers[strtolower(trim($name))][] = trim($value);
        }

        return $headers;
    }

    #[DataProvider('responseHeaderRecordingProvider')]
    public function testSentResponseHeadersAreExposed(string $path): void
    {
        $headers = $this->parseHeaders(file_get_contents($path));
        $exposed = array_map('strtolower', array_map('trim', explode(',', implode(',', $headers['access-control-expose-headers'] ?? []))));
        $this->assertNotContains('*', $exposed, 'Exposed headers must be listed explicitly.');
        $allowed = array_map('trim', explode(',', implode(',', $headers['access-control-allow-headers'] ?? [])));
        $this->assertNotContains('*', $allowed, 'Allowed headers must be listed explicitly.');
        $this->assertContains('Authorization', $allowed);

        foreach (array_keys($headers) as $name) {
            if (str_starts_with($name, 'access-control-') || in_array($name, [...self::SAFELISTED_RESPONSE_HEADERS, ...self::IRRELEVANT_RESPONSE_HEADERS], true)) {
                continue;
            }
            $this->assertContains($name, $exposed, sprintf("Header '%s' is sent, but not listed in 'Access-Control-Expose-Headers'.", $name));
        }
    }

    /**
     * @return list<string> lowercase header names
     */
    private function getHeadersReadFromRequestsInSource(): array
    {
        $names = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(realpath(self::SOURCE_ROOT), FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file instanceof SplFileInfo || 'php' !== $file->getExtension()) {
                continue;
            }
            preg_match_all("/headers->(?:get|has)\\('([A-Za-z-]+)'/", file_get_contents($file->getPathname()), $matches);
            foreach ($matches[1] as $name) {
                $names[strtolower($name)] = true;
            }
        }

        return array_keys($names);
    }

    /**
     * @return list<string> lowercase header names
     */
    private function getHeadersAllowedByAnyEndpoint(): array
    {
        $corsService = new CorsService(new EmberNexusConfiguration());
        $allowed = [];
        foreach (glob(realpath(self::SOURCE_ROOT).'/Controller/*/*Controller.php') ?: [] as $file) {
            $class = 'App\\Controller\\'.basename(dirname($file)).'\\'.basename($file, '.php');
            foreach ((new ReflectionClass($class))->getMethods() as $method) {
                if (0 === count($method->getAttributes(Route::class))) {
                    continue;
                }
                $allowed = [...$allowed, ...$corsService->getAllowedRequestHeaders(sprintf('%s::%s', $class, $method->getName()))];
            }
        }

        return array_values(array_unique(array_map('strtolower', $allowed)));
    }

    public function testReadRequestHeadersAreAllowedByAnEndpoint(): void
    {
        $allowed = $this->getHeadersAllowedByAnyEndpoint();
        $this->assertNotSame([], $allowed);
        $this->assertContains('authorization', $allowed);

        foreach ($this->getHeadersReadFromRequestsInSource() as $name) {
            if (in_array($name, [...self::FORBIDDEN_REQUEST_HEADERS, ...self::SERVER_ONLY_HEADERS], true)) {
                continue;
            }
            $this->assertContains($name, $allowed, sprintf("Header '%s' is read from requests, but no endpoint lists it in 'Access-Control-Allow-Headers', see EndpointCorsHeaders.", $name));
        }
    }
}
