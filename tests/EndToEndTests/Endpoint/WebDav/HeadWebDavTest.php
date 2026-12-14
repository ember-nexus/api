<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\WebDav;

use PHPUnit\Framework\Attributes\Group;

#[Group('test')]
class HeadWebDavTest extends BaseWebDavTestCase
{
    private const string TOKEN = 'secret-token:WebDavHeadScenarioAaaa';
    private const string ROOT = '02IiNr0FNRCkxegSqJFaDdnU6rVspMtIwcXO2';

    public function testHeadOfExplicitAndImplicitFile(): void
    {
        foreach (['hello.txt', 'implicit.txt'] as $name) {
            $uri = $this->webDavPath(self::ROOT, $name);
            $head = $this->runHeadRequest($uri, self::TOKEN);
            $get = $this->runRequest('GET', $uri, self::TOKEN);

            $this->assertSame(200, $head->getStatusCode());
            $this->assertSame('', (string) $head->getBody());
            foreach (['Content-Type', 'Content-Length', 'ETag', 'Last-Modified'] as $header) {
                $this->assertNotSame('', $head->getHeaderLine($header), sprintf('%s of %s', $header, $name));
                $this->assertSame($get->getHeaderLine($header), $head->getHeaderLine($header), sprintf('%s of %s', $header, $name));
            }
        }
    }

    public function testHeadOfCollection(): void
    {
        $response = $this->runHeadRequest($this->webDavPath(self::ROOT, 'folder'), self::TOKEN);

        $this->assertSame(405, $response->getStatusCode());
        $this->assertSame('DELETE, OPTIONS', $response->getHeaderLine('Allow'));
    }

    public function testHeadOfMissingFile(): void
    {
        $this->assertSame(404, $this->runHeadRequest($this->webDavPath(self::ROOT, 'unknown.txt'), self::TOKEN)->getStatusCode());
    }
}
