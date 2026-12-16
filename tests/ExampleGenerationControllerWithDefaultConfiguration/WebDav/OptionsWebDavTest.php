<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\WebDav;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;

class OptionsWebDavTest extends BaseRequestTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';
    private const string RECORDINGS = 'tests/Recordings/api-endpoints/webdav/options-webdav/';

    public function testOptionsWebDavSuccess204(): void
    {
        $response = $this->runRequest('OPTIONS', '/webdav/02IiNr0GQ0YXwRhzkqqZ1fADcu61xsjK8F9KK/');

        $this->assertSame(204, $response->getStatusCode());
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(self::PATH_TO_ROOT, self::RECORDINGS.'204-response-header.txt', $response);
    }
}
