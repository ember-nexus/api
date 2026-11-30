<?php

declare(strict_types=1);

namespace App\Service\Schema;

use App\Exception\Client400BadContentException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Security\AuthProvider;
use App\Type\Schema\EmbeddedExpressionResult;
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
 *
 * A rule is satisfied if, and only if, it returns `true`. Everything else rejects the write: `false`, a string (which is
 * used as the error message), any other value, no value, a crash, a timeout and disabled expressions. The write is only
 * done if all rules are satisfied.
 *
 * The rules are evaluated by the embedded Expr engine (the `EmberNexus\Expr` extension of the FrankenPHP binary, one
 * call for all rules, with cached compiled programs). The rules are written by administrators; expressions of users
 * are run by {@see \App\Service\ExpressionService} in the sandboxed `expr-cli` instead.
 */
class SchemaRuleService
{
    public function __construct(
        private EmbeddedExpressionService $embeddedExpressionService,
        private AuthProvider $authProvider,
        private LoggerInterface $logger,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
    ) {
    }

    /**
     * @param array<string, mixed>      $changedProperties  the properties of the request
     * @param array<string, mixed>|null $existingProperties the properties before the request, null if the element is created
     *
     * @throws Client400BadContentException if a rule is not satisfied
     */
    public function evaluate(SchemaDefinition $schema, array $changedProperties, ?array $existingProperties): void
    {
        $rules = $schema->getRules();
        if ([] === $rules) {
            return;
        }
        $previous = null === $existingProperties ? null : $this->normalize($existingProperties);
        $changes = $this->normalize($changedProperties);
        $document = $previous ?? [];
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
            'type' => $schema->getName(),
            'document' => [] === $document ? new stdClass() : $document,
            'previous' => [] === ($previous ?? []) ? new stdClass() : $previous,
            'changes' => [] === $changes ? new stdClass() : $changes,
            'user' => ['id' => $this->getUserId()],
        ];
        $embeddedResults = $this->evaluateRules($schema, $rules, $parameters);
        foreach ($rules as $index => $rule) {
            $this->evaluateRule($schema, $rule, $embeddedResults[$index] ?? null);
        }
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
     * @param array<array-key, mixed> $properties
     *
     * @return array<array-key, mixed> only JSON compatible values
     */
    private function normalize(array $properties): array
    {
        /** @psalm-suppress MixedAssignment */
        foreach ($properties as $key => $value) {
            $properties[$key] = $this->normalizeValue($value);
        }

        return $properties;
    }

    private function normalizeValue(mixed $value): mixed
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format(DateTimeInterface::ATOM);
        }
        if ($value instanceof ArrayObject) {
            $value = $value->getArrayCopy();
        } elseif ($value instanceof stdClass) {
            $value = get_object_vars($value);
        } elseif ($value instanceof Stringable) {
            return (string) $value;
        }
        if (is_array($value)) {
            return $this->normalize($value);
        }

        return is_object($value) ? null : $value;
    }
}
