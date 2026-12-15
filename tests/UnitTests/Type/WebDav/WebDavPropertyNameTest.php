<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Type\WebDav;

use App\Type\WebDav\WebDavPropertyName;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(WebDavPropertyName::class)]
class WebDavPropertyNameTest extends TestCase
{
    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function validityProvider(): array
    {
        return [
            'dav property' => ['DAV:', 'getetag', true],
            'no namespace' => ['', 'plain', true],
            'unicode letters' => ['https://example.com/ns#', 'Ünï', true],
            'dots, dashes and digits' => ['urn:x', 'a.b-c_9', true],
            'url with query' => ['urn:a?b=c&d', 'a', true],
            'empty name' => ['DAV:', '', false],
            'starts with digit' => ['DAV:', '1a', false],
            'starts with dash' => ['DAV:', '-a', false],
            'colon in name' => ['DAV:', 'a:b', false],
            'space in name' => ['DAV:', 'a b', false],
            'angle bracket in name' => ['DAV:', 'a>b', false],
            'name starting with xml' => ['urn:x', 'XmlThing', false],
            'reserved xml namespace' => ['http://www.w3.org/XML/1998/namespace', 'a', false],
            'reserved xmlns namespace' => ['http://www.w3.org/2000/xmlns/', 'a', false],
            'control character in namespace' => ["urn:a\x01", 'a', false],
            'space in namespace' => ['urn:a b', 'a', false],
            'quote in namespace' => ['urn:a"b', 'a', false],
        ];
    }

    #[DataProvider('validityProvider')]
    public function testIsValid(string $namespace, string $name, bool $expected): void
    {
        $this->assertSame($expected, WebDavPropertyName::isValid($namespace, $name));
    }

    public function testLengthLimits(): void
    {
        $limit = WebDavPropertyName::MAX_LENGTH;

        $this->assertTrue(WebDavPropertyName::isValid('DAV:', str_repeat('a', $limit)));
        $this->assertFalse(WebDavPropertyName::isValid('DAV:', str_repeat('a', $limit + 1)));
        $this->assertTrue(WebDavPropertyName::isValid(str_repeat('a', $limit), 'a'));
        $this->assertFalse(WebDavPropertyName::isValid(str_repeat('a', $limit + 1), 'a'));
    }

    public function testEquals(): void
    {
        $name = new WebDavPropertyName('DAV:', 'getetag');

        $this->assertTrue($name->equals(new WebDavPropertyName('DAV:', 'getetag')));
        $this->assertFalse($name->equals(new WebDavPropertyName('urn:x', 'getetag')));
        $this->assertFalse($name->equals(new WebDavPropertyName('DAV:', 'getetag2')));
    }
}
