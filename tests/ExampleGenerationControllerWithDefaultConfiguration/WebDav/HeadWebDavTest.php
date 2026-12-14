<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\WebDav;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;

/**
 * Read-only requests on the files of the scenario `endpoint.webdav.get`.
 */
class HeadWebDavTest extends BaseRequestTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';
    private const string TOKEN = 'secret-token:WebDavGetScenarioAaaaa';
    private const string ROOT = '02IiNr0FNRCkxSjnvFl7jAKs44BjVKXVi0PHh';

    public function testHeadWebDavSuccess200(): void
    {
        $response = $this->runHeadRequest(sprintf('/webdav/%s/hello.txt', self::ROOT), self::TOKEN);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/webdav/head-webdav/200-response-header.txt',
            $response
        );
    }

    public function testHeadWebDavFailure401(): void
    {
        $response = $this->runHeadRequest(sprintf('/webdav/%s/hello.txt', self::ROOT), 'thisTokenDoesNotExist');
        $this->assertSame(401, $response->getStatusCode());
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/webdav/head-webdav/401-response-header.txt',
            $response
        );
    }

    public function testHeadWebDavFailure404(): void
    {
        $response = $this->runHeadRequest(sprintf('/webdav/%s/does-not-exist.txt', self::ROOT), self::TOKEN);
        $this->assertSame(404, $response->getStatusCode());
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/webdav/head-webdav/404-response-header.txt',
            $response
        );
    }
}
