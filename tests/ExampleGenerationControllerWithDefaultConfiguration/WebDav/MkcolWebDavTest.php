<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\WebDav;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;

/**
 * The created folder is deleted again, the scenario `endpoint.webdav.mkcol` stays as it is.
 */
class MkcolWebDavTest extends BaseRequestTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';
    private const string RECORDINGS = 'tests/Recordings/api-endpoints/webdav/mkcol-webdav/';
    private const string TOKEN = 'secret-token:WebDavMkcolScenarioAaa';
    private const string READER_TOKEN = 'secret-token:WebDavMkcolReaderAaaaa';
    private const string ROOT = '02IiNr0GQ0M8XG6VeTCTCEJhYK1pCYGWMAcQw';

    public function testMkcolWebDavSuccess201AndFailure405(): void
    {
        $response = $this->runRequest('MKCOL', sprintf('/webdav/%s/example-mkcol/', self::ROOT), self::TOKEN);
        $this->assertSame(201, $response->getStatusCode());
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'201-response-header.txt',
            $response
        );

        // the second request finds the folder which the first one created
        $response = $this->runRequest('MKCOL', sprintf('/webdav/%s/example-mkcol/', self::ROOT), self::TOKEN);
        $this->assertIsProblemResponse($response, 405);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'405-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'405-response-body.json',
            $response
        );

        $this->assertIsDeletedResponse($this->runDeleteRequest(sprintf('/webdav/%s/example-mkcol/', self::ROOT), self::TOKEN));
    }

    public function testMkcolWebDavFailure401(): void
    {
        $response = $this->runRequest('MKCOL', sprintf('/webdav/%s/example-mkcol/', self::ROOT), 'thisTokenDoesNotExist');
        $this->assertIsProblemResponse($response, 401);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'401-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'401-response-body.json',
            $response
        );
    }

    public function testMkcolWebDavFailure403(): void
    {
        $response = $this->runRequest('MKCOL', sprintf('/webdav/%s/example-mkcol/', self::ROOT), self::READER_TOKEN);
        $this->assertIsProblemResponse($response, 403);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'403-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'403-response-body.json',
            $response
        );
    }

    public function testMkcolWebDavFailure409(): void
    {
        $response = $this->runRequest('MKCOL', sprintf('/webdav/%s/missing/example-mkcol/', self::ROOT), self::TOKEN);
        $this->assertIsProblemResponse($response, 409);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'409-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'409-response-body.json',
            $response
        );
    }

    public function testMkcolWebDavFailure415(): void
    {
        $response = $this->runUploadRequest('MKCOL', sprintf('/webdav/%s/example-mkcol/', self::ROOT), '<D:mkcol xmlns:D="DAV:"/>', self::TOKEN, ['Content-Type' => 'application/xml']);
        $this->assertIsProblemResponse($response, 415);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'415-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'415-response-body.json',
            $response
        );
    }
}
