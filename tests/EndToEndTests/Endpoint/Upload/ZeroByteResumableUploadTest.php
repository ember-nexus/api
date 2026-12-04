<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Upload;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Verifies that a zero-length file can be created through the resumable upload flow: an empty creation request
 * followed by an empty completing PATCH. This goes through the S3 multipart merge path rather than a direct upload.
 */
#[Group('test')]
class ZeroByteResumableUploadTest extends BaseRequestTestCase
{
    private const string TOKEN = 'secret-token:1nc1pFdBO2QLYRMMvULgtQ';

    public function testZeroByteFileCanBeUploadedAcrossTwoResumableRequests(): void
    {
        $elementResponse = $this->runPostRequest(
            '/',
            self::TOKEN,
            [
                'type' => 'Data',
                'data' => [
                    'name' => 'zero-byte-resumable-upload',
                ],
            ]
        );
        $elementId = $this->getUuidFromLocation($elementResponse);

        $createUploadResponse = $this->runUploadRequest(
            'POST',
            sprintf('/%s/file', $elementId),
            '',
            self::TOKEN,
            [
                'Upload-Complete' => '?0',
                'Content-Type' => 'application/octet-stream',
            ]
        );
        $this->assertNoContentResponse($createUploadResponse, true);
        $this->assertSame('?0', $createUploadResponse->getHeader('Upload-Complete')[0]);
        $this->assertSame('0', $createUploadResponse->getHeader('Upload-Offset')[0]);
        $uploadId = $this->getUuidFromLocation($createUploadResponse);

        $finishUploadResponse = $this->runUploadRequest(
            'PATCH',
            sprintf('/upload/%s', $uploadId),
            '',
            self::TOKEN,
            [
                'Upload-Complete' => '?1',
                'Upload-Offset' => 0,
                'Content-Type' => 'application/partial-upload',
            ]
        );
        $this->assertAcceptedAndFinalize($finishUploadResponse, $uploadId);
        $this->assertSame('?1', $finishUploadResponse->getHeader('Upload-Complete')[0]);
        $this->assertSame('0', $finishUploadResponse->getHeader('Upload-Offset')[0]);

        $downloadResponse = $this->runGetRequest(sprintf('/%s/file', $elementId), self::TOKEN);
        $this->assertSame(200, $downloadResponse->getStatusCode());
        $this->assertSame(['0'], $downloadResponse->getHeader('Content-Length'));
        $this->assertSame('', (string) $downloadResponse->getBody());
        $this->assertSame(['application/x-empty'], $downloadResponse->getHeader('Content-Type'));

        $elementResponseAfter = $this->runGetRequest(sprintf('/%s', $elementId), self::TOKEN);
        $body = $this->getBody($elementResponseAfter);
        $this->assertSame(0, $body['file']['contentLength']);
        $this->assertSame(hash('sha256', ''), $body['file']['hash']['sha256']);

        $this->runDeleteRequest(sprintf('/%s', $elementId), self::TOKEN);
    }

    /**
     * A zero-byte upload consists of one empty chunk with the offset 0. Status requests check the consistency of an
     * upload which is being finalized; they once took this for an inconsistency and deleted the upload while the worker
     * was finalizing it, which made the upload disappear depending on which came first.
     */
    public function testStatusRequestsDuringTheFinalizationKeepAZeroByteUpload(): void
    {
        $elementId = $this->getUuidFromLocation($this->runPostRequest('/', self::TOKEN, ['type' => 'Data', 'data' => ['name' => 'zero-byte-status-during-finalization']]));
        $createUploadResponse = $this->runUploadRequest('POST', sprintf('/%s/file', $elementId), '', self::TOKEN, ['Upload-Complete' => '?0', 'Content-Type' => 'application/octet-stream']);
        $uploadId = $this->getUuidFromLocation($createUploadResponse);
        $finishUploadResponse = $this->runUploadRequest('PATCH', sprintf('/upload/%s', $uploadId), '', self::TOKEN, ['Upload-Complete' => '?1', 'Upload-Offset' => 0, 'Content-Type' => 'application/partial-upload']);
        $this->assertSame(202, $finishUploadResponse->getStatusCode());

        // no worker ran yet: the upload is finalizing, and asking for its status must not delete it
        foreach ([1, 2] as $attempt) {
            $statusResponse = $this->runHeadRequest(sprintf('/upload/%s', $uploadId), self::TOKEN);
            $this->assertSame(204, $statusResponse->getStatusCode(), sprintf('status request %d', $attempt));
        }

        $this->assertSame('completed', $this->finalizeUpload($uploadId, self::TOKEN));
        $this->runDeleteRequest(sprintf('/%s', $elementId), self::TOKEN);
    }
}
