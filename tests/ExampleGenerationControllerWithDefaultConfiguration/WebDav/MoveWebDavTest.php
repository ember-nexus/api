<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\WebDav;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * The created folders are deleted again, the scenario `endpoint.webdav.move` stays as it is.
 */
class MoveWebDavTest extends BaseRequestTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';
    private const string RECORDINGS = 'tests/Recordings/api-endpoints/webdav/move-webdav/';
    private const string TOKEN = 'secret-token:WebDavMoveScenarioAaaa';
    private const string READER_TOKEN = 'secret-token:WebDavMoveReaderAaaaaa';
    private const string ROOT = '02IiNr0GQ2MB3djsysHQFuOYLRlOXVKlgbI9I';

    private function move(string $name, ?string $destination, string $token = self::TOKEN, array $headers = []): ResponseInterface
    {
        if (null !== $destination) {
            $headers['Destination'] = sprintf('/webdav/%s/%s', self::ROOT, $destination);
        }

        return $this->runRequest('MOVE', sprintf('/webdav/%s/%s', self::ROOT, $name), $token, headers: $headers);
    }

    private function createFolder(string $name): void
    {
        $this->assertSame(201, $this->runRequest('MKCOL', sprintf('/webdav/%s/%s', self::ROOT, $name), self::TOKEN)->getStatusCode());
    }

    private function deleteFolder(string $name): void
    {
        $this->assertIsDeletedResponse($this->runDeleteRequest(sprintf('/webdav/%s/%s', self::ROOT, $name), self::TOKEN));
    }

    public function testMoveWebDavSuccess201And204(): void
    {
        $this->createFolder('example-move');

        $response = $this->move('example-move', 'example-moved');
        $this->assertSame(201, $response->getStatusCode());
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'201-response-header.txt',
            $response
        );

        // the folder is owned by the root and a second folder, moving it onto the latter only removes the former
        $this->createFolder('example-target');
        $parentId = $this->getIdOfChild('example-target');
        $folderId = $this->getIdOfChild('example-moved');
        $this->assertIsCreatedResponse($this->runPostRequest('/', self::TOKEN, ['type' => 'OWNS', 'start' => $parentId, 'end' => $folderId]));
        $response = $this->move('example-moved', 'example-target/example-moved');
        $this->assertSame(204, $response->getStatusCode());
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'204-response-header.txt',
            $response
        );

        $this->deleteFolder('example-target');
    }

    private function getIdOfChild(string $name): string
    {
        $body = $this->getBody($this->runGetRequest(sprintf('/%s/children?pageSize=100', self::ROOT), self::TOKEN));
        foreach ($body['nodes'] as $node) {
            if (($node['data']['name'] ?? null) === $name) {
                return $node['id'];
            }
        }
        $this->fail(sprintf('Child %s not found.', $name));
    }

    public function testMoveWebDavFailures(): void
    {
        $this->createFolder('example-source');

        $response = $this->move('example-source', null);
        $this->assertIsProblemResponse($response, 400);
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

        $response = $this->move('example-source', 'example-renamed', self::READER_TOKEN);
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

        $response = $this->move('example-source', 'missing/example-renamed');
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

        $this->createFolder('example-existing');
        $response = $this->move('example-source', 'example-existing', headers: ['Overwrite' => 'F']);
        $this->assertIsProblemResponse($response, 412);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'412-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'412-response-body.json',
            $response
        );

        $response = $this->runRequest('MOVE', sprintf('/webdav/%s/example-source', self::ROOT), self::TOKEN, headers: ['Destination' => 'https://other.example.com/webdav/example']);
        $this->assertIsProblemResponse($response, 502);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'502-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'502-response-body.json',
            $response
        );

        // the root of the path has a fixed id, so the message of the recording does not change between runs
        $lock = $this->runUploadRequest(
            'LOCK',
            sprintf('/webdav/%s/', self::ROOT),
            '<D:lockinfo xmlns:D="DAV:"><D:lockscope><D:exclusive/></D:lockscope><D:locktype><D:write/></D:locktype></D:lockinfo>',
            self::TOKEN,
            ['Content-Type' => 'application/xml', 'Depth' => '0']
        );
        $this->assertSame(200, $lock->getStatusCode());
        $response = $this->move('example-source', 'example-renamed');
        $this->assertIsProblemResponse($response, 423);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'423-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'423-response-body.json',
            $response
        );

        $this->assertSame(204, $this->runRequest('UNLOCK', sprintf('/webdav/%s/', self::ROOT), self::TOKEN, headers: ['Lock-Token' => $lock->getHeaderLine('Lock-Token')])->getStatusCode());
        $this->deleteFolder('example-source');
        $this->deleteFolder('example-existing');
    }

    public function testMoveWebDavFailure401(): void
    {
        $response = $this->move('example-source', 'example-renamed', 'thisTokenDoesNotExist');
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

    public function testMoveWebDavFailure404(): void
    {
        $response = $this->move('missing', 'example-renamed');
        $this->assertIsProblemResponse($response, 404);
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
