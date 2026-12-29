<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\ExternalId;

use App\Exception\Client400BadContentException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Service\ExternalId\ExternalIdParser;
use App\Type\ExternalId;
use App\Type\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[CoversClass(ExternalIdParser::class)]
class ExternalIdParserTest extends TestCase
{
    private function parser(): ExternalIdParser
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('https://example.com/error');

        return new ExternalIdParser(new Client400BadContentExceptionFactory($urlGenerator));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidKeys(): iterable
    {
        yield 'missing' => [null];
        yield 'string' => ['42'];
        yield 'empty list' => [[]];
        yield 'empty string' => [['42', '']];
        yield 'number' => [[42]];
        yield 'object' => [['a' => '1']];
        yield 'line break' => [["a\nb"]];
        yield 'delete character' => [["a\x7F"]];
        yield 'not normalized' => [["Ko\u{0308}ln"]];
        yield 'invalid utf-8' => [["\xFF"]];
        yield 'too many parts' => [array_fill(0, 17, 'a')];
        yield 'too many bytes' => [[str_repeat('a', 2000), str_repeat('b', 49)]];
    }

    #[DataProvider('invalidKeys')]
    public function testInvalidKeysAreRejected(mixed $key): void
    {
        $this->expectException(Client400BadContentException::class);

        $this->parser()->parseObject(['collection' => Uuid::generate()->toString(), 'key' => $key], 'externalId');
    }

    public function testKeysAtTheLimitsAreAccepted(): void
    {
        foreach ([array_fill(0, 16, 'a'), [str_repeat('a', 2000), str_repeat('b', 48)]] as $key) {
            $this->assertSame($key, $this->parser()->parseObject(['collection' => Uuid::generate()->toString(), 'key' => $key], 'externalId')->key);
        }
    }

    public function testTheCollectionCanBeGivenByDefault(): void
    {
        $collection = Uuid::generate();

        $externalId = $this->parser()->parseObject(['key' => ['42']], 'externalId', $collection);

        $this->assertTrue($collection->equals($externalId->collection));
        $this->assertSame(['42'], $externalId->key);
    }

    public function testTheIdOfAResponseCanBeSentBackIfItMatches(): void
    {
        $value = ExternalId::fromKey(Uuid::generate(), ['42'])->toArray();

        $this->assertSame($value['id'], $this->parser()->parseObject($value, 'externalId')->toString());

        $this->expectException(Client400BadContentException::class);
        $this->parser()->parseObject([...$value, 'key' => ['43']], 'externalId');
    }

    public function testReferencesCanBeUuidsStringsOrObjects(): void
    {
        $externalId = ExternalId::fromKey(Uuid::generate(), ['42']);
        $uuid = Uuid::generate();

        $this->assertInstanceOf(Uuid::class, $this->parser()->parseReference($uuid->toString(), 'start'));
        $this->assertInstanceOf(ExternalId::class, $this->parser()->parseReference($externalId->toString(), 'start'));
        $this->assertInstanceOf(ExternalId::class, $this->parser()->parseReference($externalId->toArray(), 'start'));

        $this->expectException(Client400BadContentException::class);
        $this->parser()->parseReference('nonsense', 'start');
    }
}
