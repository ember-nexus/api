<?php

declare(strict_types=1);

namespace App\Type;

/**
 * The address of an element by the key which it has in another system: `<collectionUuid>-<hash>`. The hash is the
 * SHA-256 of the key, its parts joined with `\n`, as base62. The key itself is only known if it was not created from
 * the string form.
 */
final readonly class ExternalId
{
    public const int HASH_LENGTH = 43;
    public const string PATTERN = '[0-9A-Za-z]{37}\-[0-9A-Za-z]{43}';

    /**
     * @param list<string>|null $key
     */
    private function __construct(
        public Uuid $collection,
        public string $hash,
        public ?array $key,
    ) {
    }

    /**
     * @param list<string> $key already validated, see {@see \App\Service\ExternalId\ExternalIdParser}
     */
    public static function fromKey(Uuid $collection, array $key): self
    {
        return new self($collection, self::hashKey($key), $key);
    }

    /**
     * @throws \App\Exception\InvalidUuidException if the value does not start with the base62 form of a UUID
     */
    public static function fromString(string $value): ?self
    {
        if (1 !== \Safe\preg_match('/^'.self::PATTERN.'$/D', $value)) {
            return null;
        }

        return new self(Uuid::fromBase62Sort(substr($value, 0, Uuid::BASE62_LENGTH)), substr($value, Uuid::BASE62_LENGTH + 1), null);
    }

    /**
     * @param list<string> $key
     */
    public static function hashKey(array $key): string
    {
        /** @var list<int> $number base 256 digits of the hash, divided by 62 over and over */
        $number = array_values(\Safe\unpack('C*', hash('sha256', implode("\n", $key), true)));
        $result = '';
        for ($digit = 0; $digit < self::HASH_LENGTH; ++$digit) {
            $remainder = 0;
            foreach ($number as $index => $byte) {
                $current = $remainder * 256 + $byte;
                $number[$index] = intdiv($current, 62);
                $remainder = $current % 62;
            }
            $result = Uuid::ALPHABET[$remainder].$result;
        }

        return $result;
    }

    public function toString(): string
    {
        return $this->collection->toString().'-'.$this->hash;
    }

    /**
     * The form which responses contain.
     *
     * @return array{id: string, collection: string, key?: list<string>}
     */
    public function toArray(): array
    {
        $result = ['id' => $this->toString(), 'collection' => $this->collection->toString()];
        if (null !== $this->key) {
            $result['key'] = $this->key;
        }

        return $result;
    }
}
