<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\WebDav;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * Helpers of the WebDAV tests: the tests arrange with the element and file API, act with WebDAV and assert with the
 * element and file API.
 */
abstract class BaseWebDavTestCase extends BaseRequestTestCase
{
    protected function createChild(string $token, string $parentId, string $type, string $name): string
    {
        $response = $this->runPostRequest(sprintf('/%s', $parentId), $token, ['type' => $type, 'data' => ['name' => $name]]);
        $this->assertIsCreatedResponse($response);

        return $this->getUuidFromLocation($response);
    }

    protected function createChildWithFile(string $token, string $parentId, string $type, string $name, string $content): string
    {
        $id = $this->createChild($token, $parentId, $type, $name);
        $this->assertIsCreatedResponse($this->sendFile($token, 'POST', $id, $content), false);

        return $id;
    }

    protected function webDavPath(string $rootId, string ...$segments): string
    {
        return sprintf('/webdav/%s/%s', $rootId, implode('/', array_map(rawurlencode(...), $segments)));
    }

    protected function putWebDav(string $token, string $uri, string $content, array $headers = []): ResponseInterface
    {
        return $this->runUploadRequest('PUT', $uri, $content, $token, array_merge(['Content-Type' => 'application/octet-stream'], $headers));
    }

    protected function assertElementExists(string $token, string $id): void
    {
        $this->assertSame(200, $this->runRequest('GET', sprintf('/%s', $id), $token)->getStatusCode());
    }

    protected function assertElementDoesNotExist(string $token, string $id): void
    {
        $this->assertIsProblemResponse($this->runRequest('GET', sprintf('/%s', $id), $token), 404);
    }

    protected function assertFileContent(string $token, string $id, string $content): void
    {
        $response = $this->runRequest('GET', sprintf('/%s/file', $id), $token);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($content, (string) $response->getBody());
    }

    protected function assertElementHasNoFile(string $token, string $id): void
    {
        $this->assertElementExists($token, $id);
        $this->assertIsProblemResponse($this->runRequest('GET', sprintf('/%s/file', $id), $token), 404);
    }

    /**
     * @return array<string> ids of the children of the element
     */
    protected function getChildIds(string $token, string $parentId): array
    {
        $body = $this->getBody($this->runRequest('GET', sprintf('/%s/children?pageSize=100', $parentId), $token));

        return array_column($body['nodes'], 'id');
    }
}
