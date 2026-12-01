<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Schema;

use App\Tests\EndToEndTests\BaseRequestTestCase;

/**
 * Rules of schemas see the file of an element as the variable `file`, and are evaluated again for every new file.
 */
class FileRulesTest extends BaseRequestTestCase
{
    use SchemaTestTrait;

    /**
     * @param list<array<string, string>> $rules
     *
     * @return array{string, string} the type and the id of an element of it
     */
    private function createElementWithRules(array $rules, array $data = ['name' => 'report']): array
    {
        $type = $this->newLabel('FileRule');
        $this->assertSame(201, $this->putSchema($type, ['mode' => 'partial', 'rules' => $rules])->getStatusCode());
        $response = $this->runPostRequest('/', $this->getSchemaAdminToken(), ['type' => $type, 'data' => $data]);
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return [$type, $this->getUuidFromLocation($response)];
    }

    public function testFilesAreCheckedByRules(): void
    {
        [, $id] = $this->createElementWithRules([['name' => 'small', 'expression' => 'file == nil || file.size <= 10', 'description' => 'Files are at most 10 bytes long.']]);
        $token = $this->getSchemaAdminToken();

        $this->assertSame(201, $this->sendFile($token, 'POST', $id, 'short')->getStatusCode());
        $response = $this->sendFile($token, 'PUT', $id, 'this is far too long');
        $this->assertIsProblemResponse($response, 400);
        $this->assertStringContainsString('Files are at most 10 bytes long.', $this->getBody($response)['detail']);
        $this->assertSame(5, $this->getBody($this->runGetRequest('/'.$id, $token))['file']['contentLength'], 'the previous file is kept');
        $this->assertSame('short', (string) $this->runGetRequest(sprintf('/%s/file', $id), $token)->getBody());
    }

    public function testRulesSeeTheExtensionMimeTypeAndHashOfTheFile(): void
    {
        [, $id] = $this->createElementWithRules([
            ['name' => 'text', 'expression' => 'file == nil || (file.extension == "txt" && file.mimeType == "text/plain" && len(file.sha256) == 64)'],
        ]);
        $token = $this->getSchemaAdminToken();

        $this->assertIsProblemResponse($this->sendFile($token, 'PUT', $id, 'plain text', ['Content-Disposition' => 'attachment; filename="report.pdf"']), 400);
        $this->assertSame(201, $this->sendFile($token, 'PUT', $id, 'plain text', ['Content-Disposition' => 'attachment; filename="report.txt"'])->getStatusCode());
    }

    /**
     * Uploads name their file with `Content-Disposition`, but neither the file nor the upload changes the property
     * `name` of the element: rules see the name of the element, the file name only decides the extension.
     */
    public function testTheFileNameOfUploadsDoesNotChangeTheNameOfTheElement(): void
    {
        [, $id] = $this->createElementWithRules([
            ['name' => 'name', 'expression' => 'document.name == "report"'],
            ['name' => 'extension', 'expression' => 'file == nil || file.extension == "csv"'],
        ]);
        $token = $this->getSchemaAdminToken();

        $this->assertSame(201, $this->sendFile($token, 'PUT', $id, 'a,b', ['Content-Disposition' => 'attachment; filename="other-name.csv"'])->getStatusCode());

        $element = $this->getBody($this->runGetRequest('/'.$id, $token));
        $this->assertSame('report', $element['data']['name']);
        $this->assertSame('csv', $element['file']['extension']);
        $this->assertStringContainsString('report.csv', $this->runGetRequest(sprintf('/%s/file', $id), $token)->getHeaderLine('Content-Disposition'));
        $this->assertIsProblemResponse($this->runPatchRequest('/'.$id, $token, ['name' => 'other-name']), 400);
    }

    public function testWritesOfElementsSeeTheirFile(): void
    {
        [, $id] = $this->createElementWithRules([['name' => 'locked', 'expression' => 'file == nil || document.locked != true', 'description' => 'Elements with a file can not be locked.']]);
        $token = $this->getSchemaAdminToken();

        $this->assertSame(204, $this->runPatchRequest('/'.$id, $token, ['locked' => false])->getStatusCode());
        $this->assertSame(201, $this->sendFile($token, 'PUT', $id, 'content')->getStatusCode());

        $response = $this->runPatchRequest('/'.$id, $token, ['locked' => true]);
        $this->assertIsProblemResponse($response, 400);
        $this->assertStringContainsString('Elements with a file can not be locked.', $this->getBody($response)['detail']);
        $this->assertSame(204, $this->runDeleteRequest(sprintf('/%s/file', $id), $token)->getStatusCode());
        $this->assertSame(204, $this->runPatchRequest('/'.$id, $token, ['locked' => true])->getStatusCode());
    }

    public function testFilesOfLockedElementsAreRejected(): void
    {
        [, $id] = $this->createElementWithRules([['name' => 'locked', 'expression' => 'operation != "file" || document.locked != true']], ['name' => 'report', 'locked' => true]);

        $this->assertIsProblemResponse($this->sendFile($this->getSchemaAdminToken(), 'PUT', $id, 'content'), 400);
    }

    public function testResumableUploadsAreCheckedWhenTheyAreCompleted(): void
    {
        // every chunk but the last one has to be at least 5 MiB long (minimum part size of S3), the rule allows exactly
        // the first chunk, the completed file is larger
        $chunkSize = 5 * 1024 * 1024;
        [, $id] = $this->createElementWithRules([['name' => 'small', 'expression' => sprintf('file == nil || file.size <= %d', $chunkSize)]]);
        $token = $this->getSchemaAdminToken();

        $response = $this->sendFile($token, 'POST', $id, str_repeat('a', $chunkSize), ['Upload-Complete' => '?0']);
        $this->assertSame(204, $response->getStatusCode(), (string) $response->getBody());
        $uploadId = $this->getUuidFromLocation($response);
        $response = $this->runUploadRequest('PATCH', '/upload/'.$uploadId, ' and the second part', $token, [
            'Upload-Complete' => '?1',
            'Upload-Offset' => (string) $chunkSize,
            'Content-Type' => 'application/partial-upload',
        ]);

        $this->assertIsProblemResponse($response, 400);
        $this->assertSame(404, $this->runHeadRequest('/upload/'.$uploadId, $token)->getStatusCode(), 'the rejected upload is deleted');
        $this->assertArrayNotHasKey('file', $this->getBody($this->runGetRequest('/'.$id, $token)));
    }
}
