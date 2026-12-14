<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\WebDav;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;

/**
 * The created file is deleted again, the scenario `endpoint.webdav.put` stays as it is.
 */
class PutWebDavTest extends BaseRequestTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';
    private const string TOKEN = 'secret-token:WebDavPutScenarioAaaaa';
    private const string ROOT = '02IiNr0FNRCkxkNSYxzMW7zlnMdXPPu9dKT6g';

    public function testPutWebDavSuccess201And204(): void
    {
        $response = $this->runUploadRequest('PUT', sprintf('/webdav/%s/example-put.txt', self::ROOT), 'Hello WebDAV.', self::TOKEN, ['Content-Type' => 'text/plain']);
        $this->assertSame(201, $response->getStatusCode());
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/webdav/put-webdav/201-response-header.txt',
            $response
        );

        // the second request replaces the file which the first one created
        $response = $this->runUploadRequest('PUT', sprintf('/webdav/%s/example-put.txt', self::ROOT), 'Hello WebDAV.', self::TOKEN, ['Content-Type' => 'text/plain']);
        $this->assertSame(204, $response->getStatusCode());
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/webdav/put-webdav/204-response-header.txt',
            $response
        );

        $this->assertIsDeletedResponse($this->runDeleteRequest(sprintf('/webdav/%s/example-put.txt', self::ROOT), self::TOKEN));
    }

    public function testPutWebDavFailure401(): void
    {
        $response = $this->runUploadRequest('PUT', sprintf('/webdav/%s/example-put.txt', self::ROOT), 'Hello WebDAV.', 'thisTokenDoesNotExist', ['Content-Type' => 'text/plain']);
        $this->assertIsProblemResponse($response, 401);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/webdav/put-webdav/401-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/webdav/put-webdav/401-response-body.json',
            $response
        );
    }

    public function testPutWebDavFailure403(): void
    {
        $response = $this->runUploadRequest('PUT', sprintf('/webdav/%s/existing.txt', self::ROOT), 'Hello WebDAV.', 'secret-token:WebDavPutReaderAaaaaaa', ['Content-Type' => 'text/plain']);
        $this->assertIsProblemResponse($response, 403);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/webdav/put-webdav/403-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/webdav/put-webdav/403-response-body.json',
            $response
        );
    }

    public function testPutWebDavFailure409(): void
    {
        $response = $this->runUploadRequest('PUT', sprintf('/webdav/%s/does-not-exist/example-put.txt', self::ROOT), 'Hello WebDAV.', self::TOKEN, ['Content-Type' => 'text/plain']);
        $this->assertIsProblemResponse($response, 409);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/webdav/put-webdav/409-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/webdav/put-webdav/409-response-body.json',
            $response
        );
    }
}
