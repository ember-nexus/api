<?php

declare(strict_types=1);

namespace App\Service\Schema;

use App\Exception\Client400BadContentException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Security\AuthProvider;
use App\Type\FileHashAlgorithm;
use App\Type\Schema\EmbeddedExpressionResult;
use App\Type\Schema\PropertyVisibility;
use App\Type\Schema\SchemaDefinition;
use ArrayObject;
use DateTimeInterface;
use Psr\Log\LoggerInterface;
use stdClass;
use Stringable;
use Throwable;

/**
 * Evaluates the Expr rules of a schema before an element is written.
 *
 * Every rule is an Expr expression, which is evaluated with these variables:
 *
 * - `operation`: `create` or `update`.
 * - `type`: the node label or relation type.
 * - `document`: the properties which the element has after the write, without internal ones.
 * - `previous`: the properties before the write, an empty object for new elements (Expr rejects field access on `nil`
 *   when it compiles the expression, so the variable is never `nil`).
 * - `changes`: the properties which the request sets, `null` stands for removed properties.
 * - `user`: `{id: string}` of the user which writes, `id` is `nil` for anonymous requests.
 * - `file`: `{size: int, mimeType: string, extension: string, sha256: string}` of the file of the element, `nil` if
 *   the element has no file.
 *
 * Rules are also evaluated when the file of an element is replaced, with the operation `file`: `file` describes the
 * new file, `document` and `previous` are the unchanged properties and `changes` is empty. Rules can therefore limit
 * files depending on the properties of the element, and properties depending on the file.
 *
 * A rule is satisfied if, and only if, it returns `true`. Everything else rejects the write: `false`, a string (which is
 * used as the error message), any other value, no value, a crash and a timeout. The write is only
 * done if all rules are satisfied.
 *
 * The rules are evaluated by the embedded Expr engine (the `EmberNexus\Expr` extension of the FrankenPHP binary, one
 * call for all rules, with cached compiled programs). The rules are written by administrators; expressions of users
 * are run by {@see \App\Service\ExpressionService} in the sandboxed `expr-cli` instead.
 */
class SchemaRuleService
{
    public const string OPERATION_FILE = 'file';

    public function __construct(
        private EmbeddedExpressionService $embeddedExpressionService,
        private AuthProvider $authProvider,
        private LoggerInterface $logger,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
    ) {
    }

    /**
     * @param array<string, mixed>      $changedProperties  the properties of the request
     * @param array<string, mixed>|null $existingProperties the properties the request is applied to, null if the element is
     *                                                      created; PUT resets them before
     * @param array<string, mixed>|null $previousProperties the stored properties before the request (`previous`), the
     *                                                      existing ones if not given
     *
     * @throws Client400BadContentException if a rule is not satisfied
     */
    public function evaluate(SchemaDefinition $schema, array $changedProperties, ?array $existingProperties, ?array $previousProperties = null): void
    {
        $rules = $schema->getRules();
        if ([] === $rules) {
            return;
        }
        $base = null === $existingProperties ? null : $this->normalize($schema, $existingProperties, true);
        $previous = null === $existingProperties ? null : $this->normalize($schema, $previousProperties ?? $existingProperties, true);
        $changes = $this->normalize($schema, $changedProperties);
        $document = $base ?? [];
        /** @psalm-suppress MixedAssignment */
        foreach ($changes as $name => $value) {
            if (null === $value) {
                unset($document[$name]);
                continue;
            }
            $document[$name] = $value;
        }
        $parameters = [
            'operation' => null === $existingProperties ? 'create' : 'update',
            'elementType' => $schema->getName(),
            'document' => [] === $document ? new stdClass() : $document,
            'previous' => [] === ($previous ?? []) ? new stdClass() : $previous,
            'changes' => [] === $changes ? new stdClass() : $changes,
            'user' => ['id' => $this->getUserId()],
            'file' => $this->describeFile($previous['file'] ?? null),
        ];
        $this->run($schema, $rules, $parameters);
    }

    /**
     * Evaluates the rules for a new file of an element, before the file is stored.
     *
     * @param array<string, mixed> $properties the properties of the element
     * @param array<string, mixed> $file       the new file, in the format of the property `file`
     *
     * @throws Client400BadContentException if a rule is not satisfied
     */
    public function evaluateFile(SchemaDefinition $schema, array $properties, array $file): void
    {
        $rules = $schema->getRules();
        if ([] === $rules) {
            return;
        }
        $document = $this->normalize($schema, $properties, true);
        unset($document['file']);
        $parameters = [
            'operation' => self::OPERATION_FILE,
            'elementType' => $schema->getName(),
            'document' => [] === $document ? new stdClass() : $document,
            'previous' => [] === $document ? new stdClass() : $document,
            'changes' => new stdClass(),
            'user' => ['id' => $this->getUserId()],
            'file' => $this->describeFile($this->normalizeValue($file)),
        ];
        $this->run($schema, $rules, $parameters);
    }

    /**
     * @param list<array<string, string>> $rules
     * @param array<string, mixed>        $parameters
     */
    private function run(SchemaDefinition $schema, array $rules, array $parameters): void
    {
        $embeddedResults = $this->evaluateRules($schema, $rules, $parameters);
        foreach ($rules as $index => $rule) {
            $this->evaluateRule($schema, $rule, $embeddedResults[$index] ?? null);
        }
    }

    /**
     * @return array<string, mixed>|null the file as rules see it, null if there is no file
     */
    private function describeFile(mixed $file): ?array
    {
        if (!is_array($file)) {
            return null;
        }
        /** @var array<array-key, mixed> $hash */
        $hash = is_array($file['hash'] ?? null) ? $file['hash'] : [];

        return [
            'size' => $file['contentLength'] ?? null,
            'mimeType' => $file['mimeType'] ?? null,
            'extension' => $file['extension'] ?? null,
            'sha256' => $hash[FileHashAlgorithm::SHA_256->value] ?? null,
        ];
    }

    /**
     * @param list<array<string, string>> $rules
     * @param array<string, mixed>        $parameters
     *
     * @return list<EmbeddedExpressionResult> one result per rule, until the first rule which is not satisfied
     */
    private function evaluateRules(SchemaDefinition $schema, array $rules, array $parameters): array
    {
        try {
            return $this->embeddedExpressionService->evaluate(
                array_map(static fn (array $rule): string => $rule['expression'] ?? '', $rules),
                $parameters,
                true
            );
        } catch (Throwable $throwable) {
            $this->logger->notice('The rules of a schema could not be evaluated, the write is rejected.', ['schema' => $schema->getName(), 'exception' => $throwable->getMessage()]);
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("The rules of the schema '%s' could not be evaluated, the request is rejected.", $schema->getName()));
        }
    }

    /**
     * @param array<string, string> $rule
     */
    private function evaluateRule(SchemaDefinition $schema, array $rule, ?EmbeddedExpressionResult $embeddedResult): void
    {
        $name = $rule['name'] ?? '';
        if (null === $embeddedResult || $embeddedResult->isFailure()) {
            $this->logger->notice('A schema rule could not be evaluated, the write is rejected.', ['schema' => $schema->getName(), 'rule' => $name, 'exception' => $embeddedResult?->getError() ?? 'The rule was not evaluated.']);
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("The rule '%s' of the schema '%s' could not be evaluated, the request is rejected.", $name, $schema->getName()));
        }
        /** @psalm-suppress MixedAssignment */
        $result = $embeddedResult->getValue();
        if (true === $result) {
            return;
        }
        $description = $rule['description'] ?? null;
        $message = match (true) {
            is_string($result) && '' !== $result => $result,
            null !== $description && '' !== $description => $description,
            default => 'The rule is not satisfied.',
        };
        throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("The rule '%s' of the schema '%s' rejected the request: %s", $name, $schema->getName(), $message));
    }

    private function getUserId(): ?string
    {
        try {
            return $this->authProvider->getUserId()->toString();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Turns properties into the values which expressions see, also used for the sources of embeddings.
     *
     * @param array<array-key, mixed> $properties
     *
     * @return array<array-key, mixed> only JSON compatible values
     */
    public function normalize(SchemaDefinition $schema, array $properties, bool $withoutNull = false): array
    {
        /** @psalm-suppress MixedAssignment */
        foreach ($properties as $key => $value) {
            // internal properties (`_` prefix, visibility internal) are not part of what rules see, and stored state has no
            // null values (PUT resets to null)
            if (str_starts_with((string) $key, '_') || PropertyVisibility::INTERNAL === PropertyVisibility::fromDefinition($schema->getProperties()[(string) $key] ?? []) || ($withoutNull && null === $value)) {
                unset($properties[$key]);
                continue;
            }
            $definition = $schema->getProperties()[(string) $key] ?? null;
            $properties[$key] = $this->toFloatsWhereDefined($this->normalizeValue($value), is_array($definition) ? $definition : null);
        }

        return $properties;
    }

    /**
     * Values of `number` properties are floats in rules, also whole ones, which JSON clients often send without fraction
     * (`2` instead of `2.0`): the kind of a number follows the schema, `integer` properties are integers.
     *
     * @param array<array-key, mixed>|null $definition
     *
     * @psalm-suppress MixedAssignment
     * @psalm-suppress MixedArgument
     */
    private function toFloatsWhereDefined(mixed $value, ?array $definition): mixed
    {
        if (null === $definition) {
            return $value;
        }
        $type = $definition['type'] ?? null;
        if ('number' === $type) {
            return is_int($value) ? (float) $value : $value;
        }
        if ('object' === $type && is_array($value)) {
            $nested = is_array($definition['properties'] ?? null) ? $definition['properties'] : [];
            $additional = is_array($definition['additionalProperties'] ?? null) ? $definition['additionalProperties'] : null;
            foreach ($value as $key => $item) {
                $itemDefinition = $nested[$key] ?? $additional;
                $value[$key] = $this->toFloatsWhereDefined($item, is_array($itemDefinition) ? $itemDefinition : null);
            }

            return $value;
        }
        if ('list' === $type && is_array($value) && is_array($definition['items'] ?? null)) {
            foreach ($value as $index => $item) {
                $value[$index] = $this->toFloatsWhereDefined($item, $definition['items']);
            }
        }

        return $value;
    }

    private function normalizeValue(mixed $value): mixed
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format(DateTimeInterface::ATOM);
        }
        if ($value instanceof ArrayObject) {
            $value = $value->getArrayCopy();
        } elseif ($value instanceof stdClass) {
            if ([] === get_object_vars($value)) {
                // empty objects stay objects for the rules
                return new stdClass();
            }
            $value = get_object_vars($value);
        } elseif ($value instanceof Stringable) {
            return (string) $value;
        }
        if (is_array($value)) {
            /** @psalm-suppress MixedAssignment */
            foreach ($value as $key => $item) {
                $value[$key] = $this->normalizeValue($item);
            }

            return $value;
        }

        return is_object($value) ? null : $value;
    }
}
