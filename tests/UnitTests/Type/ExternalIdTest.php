<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Type;

use App\Type\ExternalId;
use App\Type\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(ExternalId::class)]
class ExternalIdTest extends TestCase
{
    /**
     * @return iterable<array{list<string>, string}>
     */
    public static function keys(): iterable
    {
        yield [['1', '23'], '889413ca491e745fd3c79c29b4828dc812113dff76f44f4ab3e069b9a38e3d86'];
        yield [['12', '3'], '6c794c768e4229b71d1e09c38ff4556e3bf0ba89425884010e527efcee9d489f'];
        yield [['42'], '73475cb40a568e8da8a045ced110137e159f890ac4da883b6b17dc651b3a8049'];
        yield [['42', 'DE'], '6ad2c9470be73884dc505a302493bc647e507d8f3c4470b3f6c84ca5372ee64d'];
        yield [['Köln'], '430b4fc55e4ef14911b1e8a24f18fb804f0b6dfc6c0ba3e27d1f14d5f9276aa6'];
    }

    /**
     * @param list<string> $key
     */
    #[DataProvider('keys')]
    public function testHashIsTheBase62FormOfTheSha256OfTheKey(array $key, string $sha256): void
    {
        $hash = ExternalId::hashKey($key);

        $this->assertSame(43, strlen($hash));
        // back to base 256, the inverse of the conversion under test
        $bytes = array_fill(0, 32, 0);
        foreach (str_split($hash) as $character) {
            $carry = (int) strpos(Uuid::ALPHABET, $character);
            for ($index = 31; $index >= 0; --$index) {
                $current = $bytes[$index] * 62 + $carry;
                $bytes[$index] = $current % 256;
                $carry = intdiv($current, 256);
            }
        }
        $this->assertSame($sha256, bin2hex(pack('C*', ...$bytes)));
    }

    public function testStringFormCanBeReadAgain(): void
    {
        $externalId = ExternalId::fromKey(Uuid::generate(), ['42', 'DE']);

        $read = ExternalId::fromString($externalId->toString());

        $this->assertSame(81, strlen($externalId->toString()));
        $this->assertNotNull($read);
        $this->assertSame($externalId->toString(), $read->toString());
        $this->assertNull($read->key);
        $this->assertArrayNotHasKey('key', $read->toArray());
    }

    public function testUuidsAreNotExternalIds(): void
    {
        $this->assertNull(ExternalId::fromString(Uuid::generate()->toString()));
        $this->assertNull(ExternalId::fromString(Uuid::generate()->toHex()));
    }
}
