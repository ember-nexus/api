<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Upload;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * The file is created in the background. A failure merging chunks and updating the element (e.g. S3 or the database
 * unreachable) is retried by the worker; if it keeps failing, the upload is marked as failed, its chunks are removed
 * and the element stays without file, so the client has to restart the upload.
 *
 * The S3 merge itself can't reliably be made to fail without disturbing concurrent tests, so this forces the
 * failure on the database side instead, via a uniqueness constraint scoped to a label no other test uses. Runs
 * in the `command` group because it manipulates a schema constraint.
 */
#[Group('command')]
class ResumableUploadUnfinalizedStateTest extends BaseRequestTestCase
{
    private const string TOKEN = 'secret-token:1nc1pFdBO2QLYRMMvULgtQ';
    // the element's own type becomes its graph label, so the constraint's label must be used by no other element;
    // the decoy carries an additional, second label so cleanup can remove it without also deleting the upload's
    // real target, which carries the first label too
    private const string LABEL = 'ResumableUploadUnfinalizedStateTestTarget';
    private const string DECOY_LABEL = 'ResumableUploadUnfinalizedStateTestDecoy';
    private const string CONSTRAINT_NAME = 'resumable_upload_unfinalized_state_test_has_file_unique';

    // the decoy node claims the only allowed `true` value of the constrained property first, so it is the
    // target's own later write of `hasFile = true` which introduces the duplicate and fails
    private function forceNextFinalizationToFailInTheDatabase(): void
    {
        $client = $this->getCypherClient();
        $client->run(sprintf('CREATE CONSTRAINT %s IF NOT EXISTS FOR (n:%s) REQUIRE n.hasFile IS UNIQUE', self::CONSTRAINT_NAME, self::LABEL));
        $client->run(sprintf('CREATE (:%s:%s {hasFile: true})', self::LABEL, self::DECOY_LABEL));
    }

    private function removeDatabaseFailureSimulation(): void
    {
        $client = $this->getCypherClient();
        $client->run(sprintf('MATCH (n:%s) DETACH DELETE n', self::DECOY_LABEL));
        $client->run(sprintf('DROP CONSTRAINT %s IF EXISTS', self::CONSTRAINT_NAME));
    }

    public function testFailingFinalizationMarksUploadAsFailedAndLeavesElementWithoutFile(): void
    {
        $this->forceNextFinalizationToFailInTheDatabase();

        try {
            $elementId = $this->getUuidFromLocation($this->runPostRequest('/', self::TOKEN, [
                'type' => self::LABEL,
                'data' => ['name' => 'resumable-upload-unfinalized-state'],
            ]));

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
            $uploadId = $this->getUuidFromLocation($createUploadResponse);

            $content = str_repeat('unfinalized-upload-content-', 64);

            $finishResponse = $this->runUploadRequest(
                'PATCH',
                sprintf('/upload/%s', $uploadId),
                $content,
                self::TOKEN,
                [
                    'Upload-Complete' => '?1',
                    'Upload-Offset' => 0,
                    'Content-Type' => 'application/partial-upload',
                ]
            );
            // the failure is not visible to the client yet, it happens in the background
            $this->assertAcceptedAndFinalize($finishResponse, $uploadId, 'failed');

            $headResponse = $this->runHeadRequest(sprintf('/upload/%s', $uploadId), self::TOKEN);
            $this->assertSame(204, $headResponse->getStatusCode());
            $this->assertSame('failed', $headResponse->getHeader('Upload-Finalization-State')[0]);
            $this->assertStringContainsString('please restart the upload', $headResponse->getHeader('Upload-Finalization-Error')[0]);

            // the failed graph write never committed, so the element still has no file
            $elementAfterFailure = $this->getBody($this->runGetRequest(sprintf('/%s', $elementId), self::TOKEN));
            $this->assertArrayNotHasKey('file', $elementAfterFailure);
            $this->assertFalse($elementAfterFailure['data']['hasFile'] ?? false);

            // a failed upload can not be resumed
            $this->assertIsProblemResponse($this->runUploadRequest(
                'PATCH',
                sprintf('/upload/%s', $uploadId),
                '',
                self::TOKEN,
                ['Upload-Complete' => '?1', 'Upload-Offset' => strlen($content), 'Content-Type' => 'application/partial-upload']
            ), 409);

            $this->runDeleteRequest(sprintf('/%s', $elementId), self::TOKEN);
        } finally {
            $this->removeDatabaseFailureSimulation();
        }
    }
}
