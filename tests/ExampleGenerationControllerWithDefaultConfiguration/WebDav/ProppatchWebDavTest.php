<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\WebDav;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;

/**
 * PROPPATCH never changes anything, so it uses the tree of the scenario `endpoint.webdav.propfind`, like PROPFIND.
 */
class ProppatchWebDavTest extends BaseRequestTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';
    private const string RECORDINGS = 'tests/Recordings/api-endpoints/webdav/proppatch-webdav/';
    private const string TOKEN = 'secret-token:WebDavPropfindOwnerAaaa';
    private const string READER_TOKEN = 'secret-token:WebDavPropfindReaderAaa';
    private const string ROOT = '02IiNr0GPz4ZRKSENaMaxr8PGbsTAL2Ql7ECE';
    private const array HEADERS = ['Content-Type' => 'application/xml'];

    public function testProppatchWebDavSuccess207(): void
    {
        $requestBody = file_get_contents(self::PATH_TO_ROOT.self::RECORDINGS.'207-request-body.xml');
        $response = $this->runUploadRequest('PROPPATCH', sprintf('/webdav/%s/hello.txt', self::ROOT), $requestBody, self::TOKEN, self::HEADERS);
        $this->assertSame(207, $response->getStatusCode());
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'207-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'207-response-body.xml',
            $response,
            false
        );
    }

    public function testProppatchWebDavFailure400(): void
    {
        $response = $this->runUploadRequest('PROPPATCH', sprintf('/webdav/%s/hello.txt', self::ROOT), 'this is not xml', self::TOKEN, self::HEADERS);
        $this->assertSame(400, $response->getStatusCode());
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'400-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'400-response-body.json',
            $response
        );
    }

    public function testProppatchWebDavFailure401(): void
    {
        $requestBody = file_get_contents(self::PATH_TO_ROOT.self::RECORDINGS.'207-request-body.xml');
        $response = $this->runUploadRequest('PROPPATCH', sprintf('/webdav/%s/hello.txt', self::ROOT), $requestBody, 'thisTokenDoesNotExist', self::HEADERS);
        $this->assertSame(401, $response->getStatusCode());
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

    public function testProppatchWebDavFailure403(): void
    {
        // the reader may see the file, but not change it
        $requestBody = file_get_contents(self::PATH_TO_ROOT.self::RECORDINGS.'207-request-body.xml');
        $response = $this->runUploadRequest('PROPPATCH', sprintf('/webdav/%s/hello.txt', self::ROOT), $requestBody, self::READER_TOKEN, self::HEADERS);
        $this->assertSame(403, $response->getStatusCode());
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

    public function testProppatchWebDavFailure404(): void
    {
        $requestBody = file_get_contents(self::PATH_TO_ROOT.self::RECORDINGS.'207-request-body.xml');
        $response = $this->runUploadRequest('PROPPATCH', sprintf('/webdav/%s/does-not-exist.txt', self::ROOT), $requestBody, self::TOKEN, self::HEADERS);
        $this->assertSame(404, $response->getStatusCode());
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'404-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'404-response-body.json',
            $response
        );
    }
}
