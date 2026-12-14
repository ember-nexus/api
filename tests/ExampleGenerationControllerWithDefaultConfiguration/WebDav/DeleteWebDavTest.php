<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\WebDav;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;

/**
 * Only deletes a file which it creates itself, the scenario `endpoint.webdav.delete` stays as it is.
 */
class DeleteWebDavTest extends BaseRequestTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';
    private const string TOKEN = 'secret-token:WebDavDeleteScenarioAa';
    private const string ROOT = '02IiNr0FNRCkxvIMwZHCmqF9S5MeOQPQYVTdT';

    public function testDeleteWebDavSuccess204(): void
    {
        $this->assertIsCreatedResponse($this->runUploadRequest('PUT', sprintf('/webdav/%s/example-delete.txt', self::ROOT), 'Hello WebDAV.', self::TOKEN, ['Content-Type' => 'text/plain']), false);

        $response = $this->runDeleteRequest(sprintf('/webdav/%s/example-delete.txt', self::ROOT), self::TOKEN);
        $this->assertSame(204, $response->getStatusCode());
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/webdav/delete-webdav/204-response-header.txt',
            $response
        );
    }

    public function testDeleteWebDavFailure401(): void
    {
        $response = $this->runDeleteRequest(sprintf('/webdav/%s/file.txt', self::ROOT), 'thisTokenDoesNotExist');
        $this->assertIsProblemResponse($response, 401);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/webdav/delete-webdav/401-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/webdav/delete-webdav/401-response-body.json',
            $response
        );
    }

    public function testDeleteWebDavFailure403(): void
    {
        $response = $this->runDeleteRequest(sprintf('/webdav/%s/', self::ROOT), self::TOKEN);
        $this->assertIsProblemResponse($response, 403);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/webdav/delete-webdav/403-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/webdav/delete-webdav/403-response-body.json',
            $response
        );
    }

    public function testDeleteWebDavFailure404(): void
    {
        $response = $this->runDeleteRequest(sprintf('/webdav/%s/does-not-exist.txt', self::ROOT), self::TOKEN);
        $this->assertIsProblemResponse($response, 404);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/webdav/delete-webdav/404-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/webdav/delete-webdav/404-response-body.json',
            $response
        );
    }
}
