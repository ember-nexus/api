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

    public function testTypesWithoutFileSettingsAreNotRestricted(): void
    {
        $id = $this->createOfType('Data');

        $this->assertSame(201, $this->sendFile($this->getAdminWithoutCapabilityToken(), 'PUT', $id, 'anything')->getStatusCode());
    }
}
