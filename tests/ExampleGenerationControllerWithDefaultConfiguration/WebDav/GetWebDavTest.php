<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\WebDav;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;

/**
 * Read-only requests on the files of the scenario `endpoint.webdav.get`.
 */
class GetWebDavTest extends BaseRequestTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';
    private const string TOKEN = 'secret-token:WebDavGetScenarioAaaaa';
    private const string ROOT = '02IiNr0FNRCkxSjnvFl7jAKs44BjVKXVi0PHh';

    public function testGetWebDavSuccess200(): void
    {
        $response = $this->runGetRequest(sprintf('/webdav/%s/hello.txt', self::ROOT), self::TOKEN);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/webdav/get-webdav/200-response-header.txt',
            $response
        );
    }

    public function testGetWebDavFailure401(): void
    {
        $response = $this->runGetRequest(sprintf('/webdav/%s/hello.txt', self::ROOT), 'thisTokenDoesNotExist');
        $this->assertIsProblemResponse($response, 401);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/webdav/get-webdav/401-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/webdav/get-webdav/401-response-body.json',
            $response
        );
    }

    public function testGetWebDavFailure404(): void
    {
        $response = $this->runGetRequest(sprintf('/webdav/%s/does-not-exist.txt', self::ROOT), self::TOKEN);
        $this->assertIsProblemResponse($response, 404);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/webdav/get-webdav/404-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/webdav/get-webdav/404-response-body.json',
            $response
        );
    }

    public function testGetWebDavFailure405(): void
    {
        $response = $this->runGetRequest(sprintf('/webdav/%s/', self::ROOT), self::TOKEN);
        $this->assertIsProblemResponse($response, 405);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/webdav/get-webdav/405-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/webdav/get-webdav/405-response-body.json',
            $response
        );
    }
}
