<?php

declare(strict_types=1);

namespace App\Service;

use App\Attribute\EndpointCorsHeaders;
use App\Attribute\EndpointSupportsEtag;
use App\Attribute\EndpointSupportsGeometryPreference;
use App\Attribute\EndpointSupportsIdempotencyKey;
use App\Type\Response\IdempotentReplayResponse;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use ReflectionException;
use ReflectionMethod;

/**
 * Decides which CORS headers a response carries. Wildcards are deliberately not used for headers: `*` does not cover
 * `Authorization` in `Access-Control-Allow-Headers`, and is not supported for exposed headers by every browser. Instead,
 * only the headers which an endpoint really uses are listed, see {@see EndpointCorsHeaders}.
 */
class CorsService
{
    /**
     * Request headers which are used by (nearly) every endpoint. `Content-Type` is only CORS-safelisted for a few
     * values, so `application/json` has to be allowed explicitly.
     *
     * @var list<string>
     */
    public const array BASE_REQUEST_HEADERS = ['Authorization', 'Content-Type'];

    /**
     * @var list<string>
     */
    public const array ETAG_REQUEST_HEADERS = ['If-Match', 'If-None-Match'];

    /**
     * @var list<string>
     */
    public const array ETAG_EXPOSED_HEADERS = ['ETag'];

    /**
     * @var list<string>
     */
    public const array IDEMPOTENCY_REQUEST_HEADERS = [IdempotencyKeyService::HEADER_NAME];

    /**
     * @var list<string>
     */
    public const array IDEMPOTENCY_EXPOSED_HEADERS = [IdempotentReplayResponse::HEADER_NAME];

    /**
     * Methods used if no route matches, e.g. in preflight requests to unknown URLs.
     *
     * @var list<string>
     */
    public const array FALLBACK_METHODS = ['GET', 'HEAD', 'POST', 'OPTIONS', 'PUT', 'PATCH', 'DELETE'];

    /**
     * How long browsers may cache a preflight response, in seconds.
     */
    public const int PREFLIGHT_MAX_AGE_IN_SECONDS = 3600;

    /**
     * @var array<string, array{list<string>, list<string>}>
     */
    private array $headersByController = [];

    public function __construct(
        private EmberNexusConfiguration $emberNexusConfiguration,
    ) {
    }

    /**
     * Returns the value of `Access-Control-Allow-Origin`, or null if the origin must not be answered with it.
     */
    public function getAllowOrigin(?string $requestOrigin): ?string
    {
        $allowedOrigins = $this->emberNexusConfiguration->getCorsAllowedOrigins();
        if (null === $allowedOrigins) {
            // parrot mode, requests without origin do not come from a browser, the answer is irrelevant for them
            return $requestOrigin ?? '*';
        }
        if (in_array('*', $allowedOrigins, true)) {
            return '*';
        }
        if (null !== $requestOrigin && in_array($requestOrigin, $allowedOrigins, true)) {
            return $requestOrigin;
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public function getAllowedRequestHeaders(?string $controller): array
    {
        return $this->getHeadersOfController($controller)[0];
    }

    /**
     * @return list<string>
     */
    public function getExposedHeaders(?string $controller): array
    {
        return $this->getHeadersOfController($controller)[1];
    }

    /**
     * @return array{list<string>, list<string>}
     */
    private function getHeadersOfController(?string $controller): array
    {
        if (null === $controller) {
            return [self::BASE_REQUEST_HEADERS, []];
        }
        if (array_key_exists($controller, $this->headersByController)) {
            return $this->headersByController[$controller];
        }
        $requestHeaders = self::BASE_REQUEST_HEADERS;
        $exposedHeaders = [];
        $reflectionMethod = $this->getReflectionMethod($controller);
        if (null !== $reflectionMethod) {
            if (count($reflectionMethod->getAttributes(EndpointSupportsEtag::class)) > 0) {
                $requestHeaders = [...$requestHeaders, ...self::ETAG_REQUEST_HEADERS];
                $exposedHeaders = [...$exposedHeaders, ...self::ETAG_EXPOSED_HEADERS];
            }
            if (count($reflectionMethod->getAttributes(EndpointSupportsGeometryPreference::class)) > 0) {
                $requestHeaders = [...$requestHeaders, 'Prefer'];
                $exposedHeaders = [...$exposedHeaders, 'Preference-Applied'];
            }
            if (count($reflectionMethod->getAttributes(EndpointSupportsIdempotencyKey::class)) > 0) {
                $requestHeaders = [...$requestHeaders, ...self::IDEMPOTENCY_REQUEST_HEADERS];
                $exposedHeaders = [...$exposedHeaders, ...self::IDEMPOTENCY_EXPOSED_HEADERS];
            }
            foreach ($reflectionMethod->getAttributes(EndpointCorsHeaders::class) as $reflectionAttribute) {
                $attribute = $reflectionAttribute->newInstance();
                $requestHeaders = [...$requestHeaders, ...$attribute->getRequestHeaders()];
                $exposedHeaders = [...$exposedHeaders, ...$attribute->getExposedHeaders()];
            }
        }

        return $this->headersByController[$controller] = [
            array_values(array_unique($requestHeaders)),
            array_values(array_unique($exposedHeaders)),
        ];
    }

    private function getReflectionMethod(string $controller): ?ReflectionMethod
    {
        if (!str_contains($controller, '::')) {
            return null;
        }
        try {
            return ReflectionMethod::createFromMethodName($controller);
        } catch (ReflectionException) {
            return null;
        }
    }
}
