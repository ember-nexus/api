<?php

declare(strict_types=1);

namespace App\Service\Schema;

use App\Type\Schema\EmbeddedExpressionResult;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use RuntimeException;
use stdClass;

use function Safe\json_decode;
use function Safe\json_encode;

/**
 * Evaluates lists of Expr expressions, the rules of schemas, inside of the API process, with the `EmberNexus\Expr` PHP
 * extension (lib/Expr/extension). Unlike {@see \App\Service\ExpressionService}, which starts the sandboxed `expr-cli` for
 * every expression, the extension keeps compiled programs in a cache and evaluates a whole list of expressions with a
 * single call. It is meant for expressions which administrators wrote (rules of schemas), not for expressions of
 * users.
 *
 * The extension is part of the FrankenPHP binary of the Docker images; it is not available to a plain PHP binary, see
 * {@see self::isAvailable()}.
 */
class EmbeddedExpressionService
{
    public const string EXTENSION_FUNCTION = 'EmberNexus\Expr\evaluate';

    public function __construct(
        private EmberNexusConfiguration $emberNexusConfiguration,
    ) {
    }

    public function isAvailable(): bool
    {
        return function_exists(self::EXTENSION_FUNCTION);
    }

    /**
     * Whether the extension is there, i.e. whether {@see findCompileErrors()} can check.
     */
    public function canEvaluate(): bool
    {
        return $this->isAvailable();
    }

    /**
     * Compiles the expressions of rules, by evaluating them once with sample variables of the shape which rules get.
     * Only compile errors count, what an expression returns or whether it fails at runtime depends on real data and
     * is ignored. The variable `user.id` is `nil` for anonymous requests and a string otherwise, which Expr type
     * checks differently, so an expression is only reported if it compiles for neither.
     *
     * @param list<string> $expressions
     *
     * @return array<int, string> the error message of every expression which does not compile, by its index; empty if
     *                            the extension is not available
     */
    public function findCompileErrors(array $expressions): array
    {
        if ([] === $expressions || !$this->canEvaluate()) {
            return [];
        }

        return array_intersect_key($this->compileWithUser($expressions, null), $this->compileWithUser($expressions, '00000000000000000000000000000'));
    }

    /**
     * Compiles the rules of workers, with sample variables of the shape which they get: the ones of schema rules and
     * `event`. Like {@see findCompileErrors()}, only compile errors count.
     *
     * @param list<string> $expressions
     *
     * @return array<int, string> the error message of every expression which does not compile, by its index; empty if
     *                            the extension is not available
     */
    public function findWorkerRuleCompileErrors(array $expressions): array
    {
        if ([] === $expressions || !$this->canEvaluate()) {
            return [];
        }
        $errors = [];
        foreach ($this->evaluate($expressions, [
            'operation' => 'update',
            'elementType' => 'Sample',
            'document' => new stdClass(),
            'previous' => new stdClass(),
            'changes' => new stdClass(),
            'user' => ['id' => '00000000000000000000000000000'],
            'file' => null,
            'event' => ['type' => 'postUpdate'],
        ]) as $index => $result) {
            if ($result->isFailure() && 'compile' === $result->getKind()) {
                $errors[$index] = (string) $result->getError();
            }
        }

        return $errors;
    }

    /**
     * Compiles the sources of embeddings, by evaluating them once with sample variables of the shape which they get
     * (`elementType` and `document`). Like {@see findCompileErrors()}, only compile errors count.
     *
     * @param list<string> $expressions
     *
     * @return array<int, string> the error message of every expression which does not compile, by its index; empty if
     *                            the extension is not available
     */
    public function findEmbeddingSourceCompileErrors(array $expressions): array
    {
        if ([] === $expressions || !$this->canEvaluate()) {
            return [];
        }
        $errors = [];
        foreach ($this->evaluate($expressions, ['elementType' => 'Sample', 'document' => new stdClass()]) as $index => $result) {
            if ($result->isFailure() && 'compile' === $result->getKind()) {
                $errors[$index] = (string) $result->getError();
            }
        }

        return $errors;
    }

    /**
     * @param list<string> $expressions
     *
     * @return array<int, string>
     */
    private function compileWithUser(array $expressions, ?string $userId): array
    {
        $errors = [];
        foreach ($this->evaluate($expressions, [
            'operation' => 'create',
            'elementType' => 'Sample',
            'document' => new stdClass(),
            'previous' => new stdClass(),
            'changes' => new stdClass(),
            'user' => ['id' => $userId],
            'file' => null,
        ]) as $index => $result) {
            if ($result->isFailure() && 'compile' === $result->getKind()) {
                $errors[$index] = (string) $result->getError();
            }
        }

        return $errors;
    }

    /**
     * Evaluates the expressions in order, with the same parameters. With $stopOnNotTrue the evaluation ends after the
     * first expression which does not return exactly `true`, so the result has less entries than there are
     * expressions. A timeout adds a result of kind `timeout` for the running expression and skips the rest.
     *
     * @param list<string>         $expressions
     * @param array<string, mixed> $parameters
     *
     * @return list<EmbeddedExpressionResult>
     *
     * @throws RuntimeException if the extension is not available or its answer is invalid
     */
    public function evaluate(array $expressions, array $parameters, bool $stopOnNotTrue = false): array
    {
        if (!$this->isAvailable()) {
            throw new RuntimeException('The EmberNexus\Expr extension is not available.');
        }
        $maxLength = $this->emberNexusConfiguration->getExpressionMaxLength();
        foreach ($expressions as $expression) {
            if (strlen($expression) > $maxLength) {
                throw new RuntimeException(sprintf('Found expression with length %d, exceeded max length of %d.', strlen($expression), $maxLength));
            }
        }

        $request = json_encode([
            'expressions' => $expressions,
            'parameters' => [] === $parameters ? new stdClass() : $parameters,
            'timeoutMs' => $this->emberNexusConfiguration->getExpressionTimeoutInMilliseconds() ?? 0,
            'stopOnNotTrue' => $stopOnNotTrue,
            'maxGeoPositions' => $this->emberNexusConfiguration->getExpressionMaxGeoPositions(),
            // whole floats are written as `2.0`, so the engine keeps them floats and only integers become integers
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);

        return $this->parseResponse($this->callExtension($request));
    }

    /**
     * Drops the compiled programs, e.g. after the rules of a schema changed.
     */
    public function reset(): void
    {
        if ($this->isAvailable()) {
            \EmberNexus\Expr\reset();
        }
    }

    /**
     * Isolated as its own seam so tests can answer without the extension.
     */
    protected function callExtension(string $request): string
    {
        return \EmberNexus\Expr\evaluate($request);
    }

    /**
     * @return list<EmbeddedExpressionResult>
     */
    private function parseResponse(string $response): array
    {
        $decoded = json_decode($response, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('The EmberNexus\Expr extension returned an invalid response.');
        }
        /** @psalm-suppress MixedAssignment */
        $error = $decoded['error'] ?? null;
        if (is_string($error) && '' !== $error) {
            throw new RuntimeException(sprintf('The EmberNexus\Expr extension rejected the request: %s', $error));
        }
        $rawResults = $decoded['results'] ?? null;
        if (!is_array($rawResults)) {
            throw new RuntimeException('The EmberNexus\Expr extension returned an invalid response.');
        }
        $results = [];
        /** @psalm-suppress MixedAssignment */
        foreach ($rawResults as $rawResult) {
            if (!is_array($rawResult)) {
                throw new RuntimeException('The EmberNexus\Expr extension returned an invalid response.');
            }
            /** @psalm-suppress MixedAssignment */
            $resultError = $rawResult['error'] ?? null;
            /** @psalm-suppress MixedAssignment */
            $kind = $rawResult['kind'] ?? null;
            if (is_string($resultError)) {
                $results[] = new EmbeddedExpressionResult(null, $resultError, is_string($kind) ? $kind : 'unknown');
                continue;
            }
            $results[] = new EmbeddedExpressionResult($rawResult['value'] ?? null);
        }

        return $results;
    }
}
