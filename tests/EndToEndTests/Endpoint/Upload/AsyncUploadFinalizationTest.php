<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Upload;

use Psr\Http\Message\ResponseInterface;

/**
 * The file of a resumable upload is created in the background after the completing `PATCH`: the request answers
 * `202 Accepted`, the upload reports its state until a worker finished it, and the record of the outcome remains
 * available for a while. The worker is only run when the test says so, so that every state can be observed.
 */
class AsyncUploadFinalizationTest extends BaseUploadTestCase
{
    private function createUpload(string $elementId): string
    {
        $response = $this->runUploadRequest(
            'POST',
            sprintf('/%s/file', $elementId),
            '',
            self::TOKEN,
            ['Upload-Complete' => '?0', 'Content-Type' => 'application/octet-stream']
        );
        $this->assertNoContentResponse($response, true);

        return $this->getUuidFromLocation($response);
    }

    private function completeUpload(string $uploadId, string $body): ResponseInterface
    {
        return $this->runUploadRequest(
            'PATCH',
            sprintf('/upload/%s', $uploadId),
            $body,
            self::TOKEN,
            ['Upload-Complete' => '?1', 'Upload-Offset' => 0, 'Content-Type' => 'application/partial-upload']
        );
    }

    private function getUploadHead(string $uploadId): ResponseInterface
    {
        return $this->runHeadRequest(sprintf('/upload/%s', $uploadId), self::TOKEN);
    }

    public function testUploadIsFinalizingUntilTheWorkerFinishedIt(): void
    {
        $elementId = $this->createElement(self::TOKEN, 'async-finalization');
        $uploadId = $this->createUpload($elementId);

        $response = $this->completeUpload($uploadId, 'some data');
        $this->assertSame(202, $response->getStatusCode());
        $this->assertSame('finalizing', $response->getHeader('Upload-Finalization-State')[0]);
        $this->assertSame('?1', $response->getHeader('Upload-Complete')[0]);

        // the file does not exist yet, the upload tells why
        $headResponse = $this->getUploadHead($uploadId);
        $this->assertSame(204, $headResponse->getStatusCode());
        $this->assertSame('finalizing', $headResponse->getHeader('Upload-Finalization-State')[0]);
        $this->assertSame('?1', $headResponse->getHeader('Upload-Complete')[0]);
        $this->assertIsProblemResponse($this->runGetRequest(sprintf('/%s/file', $elementId), self::TOKEN), 404);

        // a completed upload can neither be appended to nor cancelled while its file is created
        $this->assertIsProblemResponse($this->completeUpload($uploadId, 'more data'), 409);
        $this->assertIsProblemResponse($this->runDeleteRequest(sprintf('/upload/%s', $uploadId), self::TOKEN), 409);

        $this->assertSame('completed', $this->finalizeUpload($uploadId, self::TOKEN));

        $headResponse = $this->getUploadHead($uploadId);
        $this->assertSame(204, $headResponse->getStatusCode());
        $this->assertSame('completed', $headResponse->getHeader('Upload-Finalization-State')[0]);
        $this->assertFalse($headResponse->hasHeader('Upload-Finalization-Error'));
        $this->assertSame('some data', (string) $this->runGetRequest(sprintf('/%s/file', $elementId), self::TOKEN)->getBody());

        // the record of a finished upload can not be appended to either
        $this->assertIsProblemResponse($this->completeUpload($uploadId, 'more data'), 409);

        // ... but it can be removed, afterwards the upload does not exist anymore
        $this->assertIsDeletedResponse($this->runDeleteRequest(sprintf('/upload/%s', $uploadId), self::TOKEN));
        $this->assertSame(404, $this->getUploadHead($uploadId)->getStatusCode());

        $this->assertIsDeletedResponse($this->runDeleteRequest(sprintf('/%s', $elementId), self::TOKEN));
    }

    public function testUploadFailsIfTheTargetGotAFileInTheMeantime(): void
    {
        $elementId = $this->createElement(self::TOKEN, 'async-finalization-failure');
        $uploadId = $this->createUpload($elementId);

        $this->assertSame(202, $this->completeUpload($uploadId, 'from the upload')->getStatusCode());

        // something else creates the file while the upload waits for its worker
        $putResponse = $this->runUploadRequest('PUT', sprintf('/%s/file', $elementId), 'from the put request', self::TOKEN, [
            'Content-Type' => 'text/plain',
            'Content-Disposition' => 'attachment; filename=other.txt',
        ]);
        $this->assertIsCreatedResponse($putResponse, false);

        $this->assertSame('failed', $this->finalizeUpload($uploadId, self::TOKEN));

        $headResponse = $this->getUploadHead($uploadId);
        $this->assertSame(204, $headResponse->getStatusCode());
        $this->assertSame('failed', $headResponse->getHeader('Upload-Finalization-State')[0]);
        $this->assertStringContainsString('already has an associated file', $headResponse->getHeader('Upload-Finalization-Error')[0]);

        // the file which was there first is untouched
        $this->assertSame('from the put request', (string) $this->runGetRequest(sprintf('/%s/file', $elementId), self::TOKEN)->getBody());

        $this->assertIsDeletedResponse($this->runDeleteRequest(sprintf('/%s', $elementId), self::TOKEN));
    }

    public function testRecordOfFinishedUploadIsNotFoundAfterItsRetentionPeriod(): void
    {
        $elementId = $this->createElement(self::TOKEN, 'async-finalization-retention');
        $uploadId = $this->createUpload($elementId);
        $this->assertSame(202, $this->completeUpload($uploadId, 'some data')->getStatusCode());
        $this->assertSame('completed', $this->finalizeUpload($uploadId, self::TOKEN));

        $result = $this->getCypherClient()->run(
            "MATCH (u:Upload {id: \$id}) SET u.expires = datetime() - duration('PT1M') RETURN count(u) AS count",
            ['id' => $uploadId]
        );
        $this->assertSame(1, $result->first()->get('count'));

        // unlike an expired upload which was not finished (410), a finished one simply does not exist anymore
        $this->assertSame(404, $this->getUploadHead($uploadId)->getStatusCode());

        $this->assertIsDeletedResponse($this->runDeleteRequest(sprintf('/%s', $elementId), self::TOKEN));
    }

    public function testDeletingTheTargetRemovesTheRecordOfAFinishedUpload(): void
    {
        $elementId = $this->createElement(self::TOKEN, 'async-finalization-target-deleted');
        $uploadId = $this->createUpload($elementId);
        $this->assertSame(202, $this->completeUpload($uploadId, 'some data')->getStatusCode());
        $this->assertSame('completed', $this->finalizeUpload($uploadId, self::TOKEN));

        $this->assertIsDeletedResponse($this->runDeleteRequest(sprintf('/%s', $elementId), self::TOKEN));

        $this->assertSame(404, $this->getUploadHead($uploadId)->getStatusCode());
    }
}
