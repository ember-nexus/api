<?php

declare(strict_types=1);

namespace App\Service\Embedding;

use App\Service\Schema\EmbeddedExpressionService;
use App\Service\Schema\SchemaRuleService;
use App\Type\Embedding\EmbeddingSourceText;
use App\Type\Schema\SchemaDefinition;
use stdClass;
use Throwable;

/**
 * Evaluates the source expressions of the embeddings of a schema, i.e. calculates the texts which are turned into
 * vectors. A source only sees the element itself:
 *
 * - `elementType`: the node label or relation type.
 * - `document`: the properties of the element, like in rules: without internal properties and without the vectors
 *   which embeddings calculate.
 *
 * A string is the text of the vector; `null` and empty strings mean that the element has no text, its vector is
 * removed. Everything else, including failed evaluations, is an error.
 */
class EmbeddingSourceService
{
    public function __construct(
        private EmbeddedExpressionService $embeddedExpressionService,
        private SchemaRuleService $schemaRuleService,
    ) {
    }

    /**
     * @return array<string, array{provider: string, source: string}> the embeddings of the schema, by property name
     */
    public function getEmbeddings(SchemaDefinition $schema): array
    {
        $embeddings = [];
        foreach ($schema->getProperties() as $name => $definition) {
            $embedding = $definition['embedding'] ?? null;
            if (!is_array($embedding)) {
                continue;
            }
            $provider = $embedding['provider'] ?? null;
            $source = $embedding['source'] ?? null;
            if (!is_string($provider) || !is_string($source)) {
                continue;
            }
            $embeddings[$name] = ['provider' => $provider, 'source' => $source];
        }

        return $embeddings;
    }

    /**
     * @param array<string, mixed> $properties the properties of the element
     *
     * @return array<string, EmbeddingSourceText> the text of every embedding of the schema, by property name
     */
    public function evaluate(SchemaDefinition $schema, array $properties): array
    {
        $embeddings = $this->getEmbeddings($schema);
        if ([] === $embeddings) {
            return [];
        }
        foreach (array_keys($embeddings) as $name) {
            unset($properties[$name]);
        }
        $document = $this->schemaRuleService->normalize($schema, $properties, true);
        $names = array_keys($embeddings);
        try {
            $results = $this->embeddedExpressionService->evaluate(
                array_map(static fn (array $embedding): string => $embedding['source'], array_values($embeddings)),
                [
                    'elementType' => $schema->getName(),
                    'document' => [] === $document ? new stdClass() : $document,
                ]
            );
        } catch (Throwable $throwable) {
            return array_fill_keys($names, EmbeddingSourceText::error($throwable->getMessage()));
        }
        $texts = [];
        foreach ($names as $index => $name) {
            $result = $results[$index] ?? null;
            if (null === $result) {
                $texts[$name] = EmbeddingSourceText::error('The source was not evaluated.');
                continue;
            }
            if ($result->isFailure()) {
                $texts[$name] = EmbeddingSourceText::error(sprintf('The source failed (%s): %s', $result->getKind() ?? 'unknown', (string) $result->getError()));
                continue;
            }
            /** @psalm-suppress MixedAssignment */
            $value = $result->getValue();
            $texts[$name] = match (true) {
                null === $value, is_string($value) && '' === trim($value) => EmbeddingSourceText::none(),
                is_string($value) => EmbeddingSourceText::text($value),
                default => EmbeddingSourceText::error(sprintf('The source returned %s, expected a string or null.', get_debug_type($value))),
            };
        }

        return $texts;
    }
}
