<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\WebDav;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;

/**
 * Read-only requests on the tree of the scenario `endpoint.webdav.propfind`. Its recordings contain timestamps and entity
 * tags of the freshly loaded dataset, which are ignored when comparing them.
 */
class PropfindWebDavTest extends BaseRequestTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';
    private const string RECORDINGS = 'tests/Recordings/api-endpoints/webdav/propfind-webdav/';
    private const string TOKEN = 'secret-token:WebDavPropfindOwnerAaaa';
    private const string ROOT = '02IiNr0GPz4ZRKSENaMaxr8PGbsTAL2Ql7ECE';

    /**
     * @var list<string> values which change whenever the dataset is loaded
     */
    private const array VOLATILE_LINES = ['<D:getlastmodified>', '<D:getetag>'];

    public function testPropfindWebDavSuccess207(): void
    {
        $requestBody = file_get_contents(self::PATH_TO_ROOT.self::RECORDINGS.'207-request-body.xml');
        $response = $this->runUploadRequest('PROPFIND', sprintf('/webdav/%s/', self::ROOT), $requestBody, self::TOKEN, ['Depth' => '1', 'Content-Type' => 'application/xml']);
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
            false,
            self::VOLATILE_LINES
        );
    }

    public function testPropfindWebDavFailure400(): void
    {
        $response = $this->runUploadRequest('PROPFIND', sprintf('/webdav/%s/', self::ROOT), 'this is not xml', self::TOKEN, ['Depth' => '1', 'Content-Type' => 'application/xml']);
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

    public function testPropfindWebDavFailure401(): void
    {
        $response = $this->runUploadRequest('PROPFIND', sprintf('/webdav/%s/', self::ROOT), '', 'thisTokenDoesNotExist', ['Depth' => '1']);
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

    public function testPropfindWebDavFailure403(): void
    {
        // without the header `Depth` the request would list the whole tree
        $response = $this->runUploadRequest('PROPFIND', sprintf('/webdav/%s/', self::ROOT), '', self::TOKEN);
        $this->assertSame(403, $response->getStatusCode());
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'403-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'403-response-body.xml',
            $response,
            false
        );
    }

    public function testPropfindWebDavFailure404(): void
    {
        $response = $this->runUploadRequest('PROPFIND', sprintf('/webdav/%s/does-not-exist.txt', self::ROOT), '', self::TOKEN, ['Depth' => '0']);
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
