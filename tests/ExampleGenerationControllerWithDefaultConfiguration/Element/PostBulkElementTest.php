<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\Element;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;
use Psr\Http\Message\ResponseInterface;

class PostBulkElementTest extends BaseRequestTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';
    private const string TOKEN = 'secret-token:PIPeJGUt7c00ENn8a5uDlc';

    public function testPostIndexBulk(): void
    {
        $response = $this->runBulkRequest('/', [
            '{"type": "Folder", "id": "02IiNr0GQeBxcU1QHWNrNeb0173Ev0T4piVFQ", "data": {"name": "bulk"}}',
            '{"type": "Data", "id": "02IiNr0GQeBxcU1G3WEqnNYJBaBqE4i5rqqyu", "data": {"name": "first"}}',
            '{"type": "RELATION", "start": "02IiNr0GQeBxcU1QHWNrNeb0173Ev0T4piVFQ", "end": "02IiNr0GQeBxcU1G3WEqnNYJBaBqE4i5rqqyu", "id": "02IiNr0GQeBxcU0CWqaLRdbz8dVNUj9CqjBXi"}',
            '{"method": "PATCH", "id": "02IiNr0GQeBxcU1rSZrExBFcw801wqxL2sEv8", "data": {"name": "changed"}}',
        ]);

        $this->assertBulkRecording('post-index', $response);
    }

    public function testPostElementBulk(): void
    {
        $response = $this->runBulkRequest('/02IiNr0GQeBxcU1QHWNrNeb0173Ev0T4piVFQ', [
            '{"type": "Data", "id": "02IiNr0GQeBxcU0qnHYJcIgw6qMmNCRAu53rn", "data": {"name": "second"}}',
            '{"method": "PATCH", "id": "02IiNr0GQeBxcU1G3WEqnNYJBaBqE4i5rqqyu", "data": {"name": "changed"}}',
        ]);

        $this->assertBulkRecording('post-element', $response);
    }

    /**
     * @param list<string> $lines
     */
    private function runBulkRequest(string $path, array $lines): ResponseInterface
    {
        $response = $this->runUploadRequest('POST', $path, implode("\n", $lines), self::TOKEN, ['Content-Type' => 'application/x-ndjson']);
        $this->assertSame(207, $response->getStatusCode(), (string) $response->getBody());

        return $response;
    }

    private function assertBulkRecording(string $endpoint, ResponseInterface $response): void
    {
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            sprintf('tests/Recordings/api-endpoints/element/%s/207-response-header.txt', $endpoint),
            $response
        );
        // failed lines identify their request, which differs every time
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            sprintf('tests/Recordings/api-endpoints/element/%s/207-response-body.ndjson', $endpoint),
            $response,
            false,
            ['urn:uuid:']
        );
    }
}
