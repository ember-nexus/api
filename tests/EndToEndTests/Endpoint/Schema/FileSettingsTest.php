<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Schema;

use App\Tests\EndToEndTests\BaseRequestTestCase;

class FileSettingsTest extends BaseRequestTestCase
{
    use SchemaTestTrait;

    private function createOfType(string $type): string
    {
        $response = $this->runPostRequest('/', $this->getAdminWithoutCapabilityToken(), ['type' => $type, 'data' => ['name' => 'file settings']]);
        $this->assertIsCreatedResponse($response);

        return $this->getUuidFromLocation($response);
    }

    public function testFilesCanBeDisabledForATypeAgain(): void
    {
        $type = $this->newLabel('Nofile');
        $this->putSchema($type, ['mode' => 'auto', 'files' => ['enabled' => false]]);
        $id = $this->createOfType($type);

        $this->assertIsProblemResponse($this->sendFile($this->getAdminWithoutCapabilityToken(), 'PUT', $id, 'hello', ['Content-Type' => 'text/plain']), 400);

        $this->putSchema($type, ['mode' => 'auto', 'files' => ['enabled' => true]]);
        $this->assertSame(201, $this->sendFile($this->getAdminWithoutCapabilityToken(), 'PUT', $id, 'hello', ['Content-Type' => 'text/plain'])->getStatusCode());
    }

    public function testMaxSizeIsEnforced(): void
    {
        $type = $this->newLabel('Small');
        $this->putSchema($type, ['mode' => 'auto', 'files' => ['maxSize' => 5]]);
        $id = $this->createOfType($type);
        $token = $this->getAdminWithoutCapabilityToken();

        $this->assertIsProblemResponse($this->sendFile($token, 'PUT', $id, 'too long content'), 400);
        $this->assertSame(201, $this->sendFile($token, 'PUT', $id, 'short')->getStatusCode());
    }

    public function testMimeTypesAreEnforced(): void
    {
        $type = $this->newLabel('Imgs');
        $this->putSchema($type, ['mode' => 'auto', 'files' => ['mimeTypes' => ['image/*']]]);
        $id = $this->createOfType($type);

        $this->assertIsProblemResponse($this->sendFile($this->getAdminWithoutCapabilityToken(), 'PUT', $id, 'plain text'), 400);
    }

    /**
     * Creates a resumable upload without a body, the first chunk follows with a `PATCH`, so the creation of the upload
     * can not check the mime type.
     *
     * @return array{string, string} id of the element and of the upload
     */
    private function createEmptyUploadOfType(string $type): array
    {
        $id = $this->createOfType($type);
        $response = $this->sendFile($this->getAdminWithoutCapabilityToken(), 'POST', $id, '', ['Upload-Complete' => '?0']);
        $this->assertSame(204, $response->getStatusCode(), (string) $response->getBody());

        return [$id, $this->getUuidFromLocation($response)];
    }

    private function appendFirstChunk(string $uploadId, string $content): \Psr\Http\Message\ResponseInterface
    {
        return $this->runUploadRequest('PATCH', '/upload/'.$uploadId, $content, $this->getAdminWithoutCapabilityToken(), [
            'Upload-Complete' => '?1',
            'Upload-Offset' => '0',
            'Content-Type' => 'application/partial-upload',
        ]);
    }

    public function testMimeTypesAreEnforcedForResumableUploadsWhoseFirstChunkFollowsLater(): void
    {
        $type = $this->newLabel('Imgs');
        $this->putSchema($type, ['mode' => 'auto', 'files' => ['mimeTypes' => ['image/*']]]);
        [$id, $uploadId] = $this->createEmptyUploadOfType($type);

        $response = $this->appendFirstChunk($uploadId, 'plain text, not an image');

        $this->assertIsProblemResponse($response, 400);
        $this->assertStringContainsString("mime type 'text/plain' is not allowed", $this->getBody($response)['detail']);
        $this->assertArrayNotHasKey('file', $this->getBody($this->runGetRequest('/'.$id, $this->getAdminWithoutCapabilityToken())));
    }

    public function testAllowedMimeTypesPassForResumableUploadsWhoseFirstChunkFollowsLater(): void
    {
        $type = $this->newLabel('Imgs');
        $this->putSchema($type, ['mode' => 'auto', 'files' => ['mimeTypes' => ['image/*']]]);
        [, $uploadId] = $this->createEmptyUploadOfType($type);

        // the smallest valid PNG, a single transparent pixel
        $png = \Safe\base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');

        // completed, the file is created in the background
        $this->assertSame(202, $this->appendFirstChunk($uploadId, $png)->getStatusCode());
    }

    public function testTypesWithoutFileSettingsAreNotRestricted(): void
    {
        $id = $this->createOfType('Data');

        $this->assertSame(201, $this->sendFile($this->getAdminWithoutCapabilityToken(), 'PUT', $id, 'anything')->getStatusCode());
    }
}
