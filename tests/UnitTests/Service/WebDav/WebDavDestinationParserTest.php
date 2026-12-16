<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\WebDav;

use App\Exception\Client400BadContentException;
use App\Exception\Server502BadGatewayException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Server502BadGatewayExceptionFactory;
use App\Service\WebDav\WebDavDestinationParser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[Small]
#[CoversClass(WebDavDestinationParser::class)]
class WebDavDestinationParserTest extends TestCase
{
    use ProphecyTrait;

    private function getParser(): WebDavDestinationParser
    {
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())->willReturn('https://mock.dev/error');

        return new WebDavDestinationParser(
            new Client400BadContentExceptionFactory($urlGenerator->reveal()),
            new Server502BadGatewayExceptionFactory($urlGenerator->reveal()),
        );
    }

    /**
     * @param array<string, string> $headers
     */
    private function getRequest(array $headers, string $url = 'http://api.localhost/webdav/root/a'): Request
    {
        $request = Request::create($url, 'MOVE');
        $request->headers->add($headers);

        return $request;
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function provideDestinations(): array
    {
        return [
            'absolute path' => ['http://api.localhost/', '/webdav/root/b'],
            'absolute URL' => ['http://api.localhost/', 'http://api.localhost/webdav/root/b'],
            'host is not case sensitive' => ['http://api.localhost/', 'http://API.localhost/webdav/root/b'],
            'scheme of KDE clients' => ['http://api.localhost/', 'webdav://api.localhost/webdav/root/b'],
            'TLS terminating proxy' => ['http://api.localhost/', 'https://api.localhost/webdav/root/b'],
            'explicit port' => ['http://api.localhost:8080/', 'http://api.localhost:8080/webdav/root/b'],
        ];
    }

    #[DataProvider('provideDestinations')]
    public function testDestination(string $url, string $destination): void
    {
        $result = $this->getParser()->parse($this->getRequest(['Destination' => $destination], $url));

        $this->assertSame('root/b', $result->path);
        $this->assertTrue($result->overwrite);
        $this->assertNull($result->depth);
    }

    public function testEncodingIsKept(): void
    {
        $result = $this->getParser()->parse($this->getRequest(['Destination' => '/webdav/root/a%2525%20b/', 'Overwrite' => 'f', 'Depth' => 'Infinity']));

        $this->assertSame('root/a%2525%20b/', $result->path);
        $this->assertFalse($result->overwrite);
        $this->assertSame('infinity', $result->depth);
    }

    /**
     * @return array<string, array{0: array<string, string>}>
     */
    public static function provideInvalidHeaders(): array
    {
        return [
            'no destination' => [[]],
            'relative path' => [['Destination' => 'webdav/root/b']],
            'query' => [['Destination' => '/webdav/root/b?a=1']],
            'fragment' => [['Destination' => '/webdav/root/b#a']],
            'other scheme' => [['Destination' => 'ftp://api.localhost/webdav/root/b']],
            'outside of WebDAV' => [['Destination' => '/other/root/b']],
            'only the prefix' => [['Destination' => '/webdav/']],
            'malformed URL' => [['Destination' => 'http://host:99999999/webdav/root/b']],
            'invalid overwrite' => [['Destination' => '/webdav/root/b', 'Overwrite' => 'yes']],
        ];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('provideInvalidHeaders')]
    public function testInvalidHeaders(array $headers): void
    {
        $this->expectException(Client400BadContentException::class);

        $this->getParser()->parse($this->getRequest($headers));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function provideOtherServers(): array
    {
        return [
            'other host' => ['http://elsewhere.localhost/webdav/root/b'],
            'other port' => ['http://api.localhost:8080/webdav/root/b'],
        ];
    }

    #[DataProvider('provideOtherServers')]
    public function testOtherServer(string $destination): void
    {
        $this->expectException(Server502BadGatewayException::class);

        $this->getParser()->parse($this->getRequest(['Destination' => $destination]));
    }
}
