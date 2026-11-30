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
 * extension (lib/ExprRules). Unlike {@see \App\Service\ExpressionService}, which starts the sandboxed `expr-cli` for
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
     * Evaluates the expressions in order, with the same parameters. With $stopOnNotTrue the evaluation ends after the
     * first expression which does not return exactly `true`, so the result has less entries than there are
     * expressions. A timeout adds a result of kind `timeout` for the running expression and skips the rest.
     *
     * @param list<string>         $expressions
     * @param array<string, mixed> $parameters
     *
     * @return list<EmbeddedExpressionResult>
     *
     * @throws RuntimeException if expressions are disabled, the extension is not available or its answer is invalid
     */
    public function evaluate(array $expressions, array $parameters, bool $stopOnNotTrue = false): array
    {
        if (!$this->emberNexusConfiguration->isExpressionEnabled()) {
            throw new RuntimeException('Expressions are disabled.');
        }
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
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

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
