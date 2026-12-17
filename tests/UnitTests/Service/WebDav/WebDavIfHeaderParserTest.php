<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\WebDav;

use App\Service\WebDav\WebDavIfHeaderParser;
use App\Type\WebDav\WebDavIfCondition;
use App\Type\WebDav\WebDavIfList;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(WebDavIfHeaderParser::class)]
#[CoversClass(WebDavIfList::class)]
#[CoversClass(WebDavIfCondition::class)]
class WebDavIfHeaderParserTest extends TestCase
{
    public function testUntaggedLists(): void
    {
        $this->assertEquals(
            [
                new WebDavIfList(null, [new WebDavIfCondition(false, false, 'opaquelocktoken:abc'), new WebDavIfCondition(false, true, '"etag"')]),
                new WebDavIfList(null, [new WebDavIfCondition(true, false, 'DAV:no-lock')]),
            ],
            (new WebDavIfHeaderParser())->parse('(<opaquelocktoken:abc> ["etag"]) (Not <DAV:no-lock>)')
        );
    }

    public function testTaggedLists(): void
    {
        $lists = (new WebDavIfHeaderParser())->parse('<http://example.com/webdav/a> (<a>) (<b>) </webdav/b> ([W/"c"])');

        $this->assertNotNull($lists);
        $this->assertSame(
            ['http://example.com/webdav/a', 'http://example.com/webdav/a', '/webdav/b'],
            array_map(static fn (WebDavIfList $list): ?string => $list->resource, $lists)
        );
        $this->assertSame('W/"c"', $lists[2]->conditions[0]->value);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function malformedProvider(): array
    {
        return [
            'empty' => [''],
            'no parentheses' => ['<a>'],
            'empty list' => ['()'],
            'open list' => ['(<a>'],
            'nested list' => ['((<a>))'],
            'dangling Not' => ['(Not)'],
            'double Not' => ['(Not Not <a>)'],
            'tag after untagged list' => ['(<a>) <b> (<c>)'],
            'tag without list' => ['<a> (<b>) <c>'],
            'two tags' => ['<a> <b> (<c>)'],
            'unquoted entity tag' => ['([etag])'],
            'other text' => ['(<a>) nonsense'],
            'too long' => ['(<'.str_repeat('a', 9000).'>)'],
            'too many lists' => [str_repeat('(<a>)', 21)],
        ];
    }

    #[DataProvider('malformedProvider')]
    public function testMalformedHeaders(string $header): void
    {
        $this->assertNull((new WebDavIfHeaderParser())->parse($header));
    }
}
