<?php

declare(strict_types=1);

namespace App\Service\ExternalId;

use App\Exception\InvalidUuidException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Type\ExternalId;
use App\Type\Uuid;
use Normalizer;
use stdClass;

/**
 * Reads external ids of requests. Nothing is corrected silently: keys which are not exactly as required are rejected.
 */
class ExternalIdParser
{
    // keys are stored with their element and returned with every read of it
    public const int MAX_KEY_PARTS = 16;
    public const int MAX_KEY_BYTES = 2048;

    private const string CONTROL_CHARACTERS = '/[\x00-\x1F\x7F]/';

    public function __construct(
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
    ) {
    }

    /**
     * The object form `{"collection": "<uuid>", "key": ["..."]}`. The field `id` of responses may be sent back.
     *
     * @param Uuid|null $defaultCollection used if the object names no collection
     */
    public function parseObject(mixed $value, string $field, ?Uuid $defaultCollection = null): ExternalId
    {
        if ($value instanceof stdClass) {
            $value = (array) $value;
        }
        if (!is_array($value) || array_is_list($value)) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate($field, 'object', $value);
        }
        foreach (array_keys($value) as $name) {
            if (!in_array($name, ['id', 'collection', 'key'], true)) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("The field '%s' is not allowed in '%s'.", $name, $field));
            }
        }
        $collection = $defaultCollection;
        if (array_key_exists('collection', $value)) {
            $collection = $this->parseUuid($value['collection'], $field.'.collection');
        }
        if (null === $collection) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("The object '%s' needs the field 'collection'.", $field));
        }
        $externalId = ExternalId::fromKey($collection, $this->parseKey($value['key'] ?? null, $field.'.key'));
        if (array_key_exists('id', $value) && $value['id'] !== $externalId->toString()) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate($field.'.id', sprintf("'%s', which belongs to the collection and key", $externalId->toString()), $value['id']);
        }

        return $externalId;
    }

    /**
     * A reference to an existing element: a UUID, an external id in its string form or in its object form.
     *
     * @param Uuid|null $defaultCollection used by the object form if it names no collection
     */
    public function parseReference(mixed $value, string $field, ?Uuid $defaultCollection = null): Uuid|ExternalId
    {
        if (is_array($value) || $value instanceof stdClass) {
            return $this->parseObject($value, $field, $defaultCollection);
        }
        if (is_string($value)) {
            try {
                $externalId = ExternalId::fromString($value);
            } catch (InvalidUuidException $exception) {
                throw $this->client400BadContentExceptionFactory->createFromTemplate($field, 'uuid or external id', $value, $exception);
            }
            if (null !== $externalId) {
                return $externalId;
            }
        }

        return $this->parseUuid($value, $field);
    }

    private function parseUuid(mixed $value, string $field): Uuid
    {
        if (!is_string($value)) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate($field, 'uuid', $value);
        }
        try {
            return Uuid::fromString($value);
        } catch (InvalidUuidException $exception) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate($field, 'uuid', $value, $exception);
        }
    }

    /**
     * @return list<string>
     *
     * @psalm-suppress MixedAssignment
     */
    private function parseKey(mixed $key, string $field): array
    {
        if (!is_array($key) || [] === $key || !array_is_list($key)) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate($field, 'a non-empty list of strings', $key);
        }
        if (count($key) > self::MAX_KEY_PARTS) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s' can have at most %d strings.", $field, self::MAX_KEY_PARTS));
        }
        $parts = [];
        $bytes = 0;
        foreach ($key as $part) {
            if (!is_string($part) || '' === $part) {
                throw $this->client400BadContentExceptionFactory->createFromTemplate($field, 'a list of non-empty strings', $part);
            }
            $bytes += strlen($part);
            if ($bytes > self::MAX_KEY_BYTES) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("The strings of '%s' can have at most %d bytes of UTF-8 in total.", $field, self::MAX_KEY_BYTES));
            }
            // isNormalized() is also false for strings which are not valid UTF-8
            if (!Normalizer::isNormalized($part, Normalizer::FORM_C) || 1 === \Safe\preg_match(self::CONTROL_CHARACTERS, $part)) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("Every string of '%s' has to be valid UTF-8 in Unicode normalization form C without control characters.", $field));
            }
            $parts[] = $part;
        }

        return $parts;
    }
}
