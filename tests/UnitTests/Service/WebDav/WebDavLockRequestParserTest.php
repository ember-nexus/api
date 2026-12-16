<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\WebDav;

use App\Exception\Client400BadContentException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Service\WebDav\WebDavLockRequestParser;
use App\Service\WebDav\WebDavXmlBodyReader;
use App\Type\Lock\LockScope;
use App\Type\WebDav\WebDavLockRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[Small]
#[CoversClass(WebDavLockRequestParser::class)]
#[CoversClass(WebDavLockRequest::class)]
class WebDavLockRequestParserTest extends TestCase
{
    use ProphecyTrait;

    private function parser(): WebDavLockRequestParser
    {
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())->willReturn('http://example.com/error');
        $factory = new Client400BadContentExceptionFactory($urlGenerator->reveal());

        return new WebDavLockRequestParser(new WebDavXmlBodyReader($factory), $factory);
    }

    public function testExclusiveLockWithOwner(): void
    {
        $request = $this->parser()->parse('<?xml version="1.0"?><D:lockinfo xmlns:D="DAV:"><D:lockscope><D:exclusive/></D:lockscope><D:locktype><D:write/></D:locktype><D:owner><D:href>http://example.com/me</D:href></D:owner></D:lockinfo>');

        $this->assertEquals(new WebDavLockRequest(LockScope::EXCLUSIVE, 'http://example.com/me'), $request);
    }

    public function testSharedLockWithoutOwner(): void
    {
        $request = $this->parser()->parse('<D:lockinfo xmlns:D="DAV:"><D:locktype><D:write/></D:locktype><D:lockscope><D:shared/></D:lockscope></D:lockinfo>');

        $this->assertEquals(new WebDavLockRequest(LockScope::SHARED, null), $request);
    }

    public function testOwnerWhitespaceIsCollapsedAndLimited(): void
    {
        $long = str_repeat('x', 2000);
        $request = $this->parser()->parse('<D:lockinfo xmlns:D="DAV:"><D:lockscope><D:exclusive/></D:lockscope><D:locktype><D:write/></D:locktype><D:owner>  a'."\n".'   b '.$long.'</D:owner></D:lockinfo>');

        $this->assertStringStartsWith('a b xxx', (string) $request->owner);
        $this->assertSame(1024, mb_strlen((string) $request->owner));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidBodyProvider(): array
    {
        return [
            'not xml' => ['hello'],
            'wrong root' => ['<D:propfind xmlns:D="DAV:"/>'],
            'no children' => ['<D:lockinfo xmlns:D="DAV:"/>'],
            'no scope' => ['<D:lockinfo xmlns:D="DAV:"><D:locktype><D:write/></D:locktype></D:lockinfo>'],
            'no type' => ['<D:lockinfo xmlns:D="DAV:"><D:lockscope><D:exclusive/></D:lockscope></D:lockinfo>'],
            'unknown scope' => ['<D:lockinfo xmlns:D="DAV:"><D:lockscope><D:both/></D:lockscope><D:locktype><D:write/></D:locktype></D:lockinfo>'],
            'unknown type' => ['<D:lockinfo xmlns:D="DAV:"><D:lockscope><D:exclusive/></D:lockscope><D:locktype><D:read/></D:locktype></D:lockinfo>'],
            'unexpected child' => ['<D:lockinfo xmlns:D="DAV:"><D:lockscope><D:exclusive/></D:lockscope><D:locktype><D:write/></D:locktype><D:other/></D:lockinfo>'],
            'wrong namespace' => ['<lockinfo><lockscope><exclusive/></lockscope><locktype><write/></locktype></lockinfo>'],
            'doctype' => ['<!DOCTYPE a [<!ENTITY b "c">]><D:lockinfo xmlns:D="DAV:"/>'],
        ];
    }

    #[DataProvider('invalidBodyProvider')]
    public function testInvalidBodies(string $body): void
    {
        $this->expectException(Client400BadContentException::class);

        /** @var non-empty-string $body */
        $this->parser()->parse($body);
    }
}
