<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Schema;

use App\Exception\Client400BadContentException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Service\Schema\ElasticsearchPropertySettingsParser;
use App\Service\Schema\SchemaDefinitionParser;
use App\Type\Schema\SchemaMode;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[Small]
#[CoversClass(SchemaDefinitionParser::class)]
class SchemaDefinitionParserTest extends TestCase
{
    use ProphecyTrait;

    private function createParser(bool $expressionsEnabled = true): SchemaDefinitionParser
    {
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())->willReturn('http://example.com/error');

        $configuration = $this->prophesize(EmberNexusConfiguration::class);
        $configuration->isExpressionEnabled()->willReturn($expressionsEnabled);
        $configuration->getExpressionMaxLength()->willReturn(100);

        return new SchemaDefinitionParser(new ElasticsearchPropertySettingsParser(new Client400BadContentExceptionFactory($urlGenerator->reveal())), $configuration->reveal(), new Client400BadContentExceptionFactory($urlGenerator->reveal()));
    }

    public function testMinimalDefinition(): void
    {
        $this->assertSame(
            ['mode' => SchemaMode::AUTO, 'properties' => [], 'files' => null, 'rules' => []],
            $this->createParser()->parseDefinition(['mode' => 'auto'])
        );
    }

    public function testPropertiesAreNormalized(): void
    {
        $parsed = $this->createParser()->parseDefinition([
            'mode' => 'strict',
            'properties' => [
                'title' => ['type' => 'string'],
                'year' => ['type' => 'integer', 'required' => true, 'nullable' => true],
            ],
        ]);

        $this->assertSame(SchemaMode::STRICT, $parsed['mode']);
        $this->assertSame(['type' => 'string', 'required' => false, 'nullable' => false], $parsed['properties']['title']);
        $this->assertSame(['type' => 'integer', 'required' => true, 'nullable' => true], $parsed['properties']['year']);
    }

    public function testNestedObjectsAndLists(): void
    {
        $parsed = $this->createParser()->parseDefinition([
            'mode' => 'partial',
            'properties' => [
                'address' => ['type' => 'object', 'properties' => ['city' => ['type' => 'keyword', 'required' => true]]],
                'emptyObject' => ['type' => 'object', 'properties' => []],
                'tags' => ['type' => 'list', 'items' => ['type' => 'keyword', 'required' => true]],
                'matrix' => ['type' => 'list', 'items' => ['type' => 'list', 'items' => ['type' => 'number']]],
            ],
        ]);

        $this->assertSame(['type' => 'keyword', 'required' => true, 'nullable' => false], $parsed['properties']['address']['properties']['city']);
        $this->assertArrayNotHasKey('properties', $parsed['properties']['emptyObject']);
        $this->assertSame(['type' => 'keyword', 'nullable' => false], $parsed['properties']['tags']['items'], 'list elements are never optional');
        $this->assertSame('number', $parsed['properties']['matrix']['items']['items']['type']);
    }

    public function testFilesAreNormalized(): void
    {
        $parsed = $this->createParser()->parseDefinition([
            'mode' => 'auto',
            'files' => ['enabled' => false, 'maxSize' => 1024, 'mimeTypes' => ['Image/PNG', 'image/*', 'image/png']],
        ]);

        $this->assertSame(['enabled' => false, 'maxSize' => 1024, 'mimeTypes' => ['image/png', 'image/*']], $parsed['files']);
    }

    public function testEmptyAndNullFilesAreNull(): void
    {
        $this->assertNull($this->createParser()->parseDefinition(['mode' => 'auto', 'files' => []])['files']);
        $this->assertNull($this->createParser()->parseDefinition(['mode' => 'auto', 'files' => null])['files']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidDefinitions(): iterable
    {
        yield 'missing mode' => [[], "requires the property 'mode'"];
        yield 'unknown mode' => [['mode' => 'loose'], 'one of auto, partial and strict'];
        yield 'mode is not a string' => [['mode' => 1], 'one of auto, partial and strict'];
        yield 'unknown top level property' => [['mode' => 'auto', 'severity' => []], "Unknown property 'severity'"];
        yield 'properties is a list' => [['mode' => 'partial', 'properties' => [['type' => 'string']]], 'object which maps property names'];
        yield 'properties is a string' => [['mode' => 'partial', 'properties' => 'x'], 'object which maps property names'];
        yield 'auto with properties' => [['mode' => 'auto', 'properties' => ['a' => ['type' => 'string']]], "mode 'auto' does not define properties"];
        yield 'property name starts with underscore' => [['mode' => 'partial', 'properties' => ['_a' => ['type' => 'string']]], 'is invalid'];
        yield 'property name with space' => [['mode' => 'partial', 'properties' => ['a b' => ['type' => 'string']]], 'is invalid'];
        yield 'reserved property name' => [['mode' => 'partial', 'properties' => ['id' => ['type' => 'string']]], 'is invalid'];
        yield 'definition is a string' => [['mode' => 'partial', 'properties' => ['a' => 'string']], 'object with the property type'];
        yield 'definition without type' => [['mode' => 'partial', 'properties' => ['a' => ['required' => true]]], 'one of boolean'];
        yield 'unknown type' => [['mode' => 'partial', 'properties' => ['a' => ['type' => 'uuid']]], 'one of boolean'];
        yield 'unknown definition key' => [['mode' => 'partial', 'properties' => ['a' => ['type' => 'string', 'min' => 1]]], "Unknown property 'min'"];
        yield 'required is not a boolean' => [['mode' => 'partial', 'properties' => ['a' => ['type' => 'string', 'required' => 'yes']]], 'boolean'];
        yield 'nested properties of a string' => [['mode' => 'partial', 'properties' => ['a' => ['type' => 'string', 'properties' => []]]], 'only allowed for the type object'];
        yield 'items of an object' => [['mode' => 'partial', 'properties' => ['a' => ['type' => 'object', 'items' => ['type' => 'string']]]], 'only allowed for the type list'];
        yield 'nested properties are not an object' => [['mode' => 'partial', 'properties' => ['a' => ['type' => 'object', 'properties' => 'x']]], 'object which maps property names'];
        yield 'invalid items' => [['mode' => 'partial', 'properties' => ['a' => ['type' => 'list', 'items' => 'x']]], 'object with the property type'];
        yield 'files is a string' => [['mode' => 'auto', 'files' => 'x'], 'object with the optional properties'];
        yield 'unknown files key' => [['mode' => 'auto', 'files' => ['limit' => 1]], "Unknown property 'limit' in 'files'"];
        yield 'files enabled is not a boolean' => [['mode' => 'auto', 'files' => ['enabled' => 1]], 'boolean'];
        yield 'files maxSize is zero' => [['mode' => 'auto', 'files' => ['maxSize' => 0]], 'positive integer'];
        yield 'files maxSize is a string' => [['mode' => 'auto', 'files' => ['maxSize' => '10']], 'positive integer'];
        yield 'files mimeTypes is not a list' => [['mode' => 'auto', 'files' => ['mimeTypes' => 'image/png']], 'list of at most'];
        yield 'files mimeType is invalid' => [['mode' => 'auto', 'files' => ['mimeTypes' => ['png']]], 'list of mime types'];
        yield 'files mimeType is not a string' => [['mode' => 'auto', 'files' => ['mimeTypes' => [1]]], 'list of mime types'];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('invalidDefinitions')]
    public function testInvalidDefinitionsAreRejected(array $body, string $expectedDetailPart): void
    {
        try {
            $this->createParser()->parseDefinition($body);
            $this->fail('Expected the definition to be rejected.');
        } catch (Client400BadContentException $exception) {
            $this->assertStringContainsString($expectedDetailPart, $exception->getDetail());
        }
    }

    public function testTooManyPropertiesAreRejected(): void
    {
        $properties = [];
        for ($i = 0; $i <= SchemaDefinitionParser::MAX_PROPERTIES_PER_LEVEL; ++$i) {
            $properties['p'.$i] = ['type' => 'string'];
        }

        $this->expectException(Client400BadContentException::class);
        $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => $properties]);
    }

    public function testTooDeepNestingIsRejected(): void
    {
        $definition = ['type' => 'string'];
        for ($i = 0; $i < SchemaDefinitionParser::MAX_DEPTH + 1; ++$i) {
            $definition = ['type' => 'object', 'properties' => ['a' => $definition]];
        }

        try {
            $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => ['a' => $definition]]);
            $this->fail('Expected the definition to be rejected.');
        } catch (Client400BadContentException $exception) {
            $this->assertStringContainsString('nested deeper', $exception->getDetail());
        }
    }

    public function testTooDeepNestingOfListsIsRejected(): void
    {
        $definition = ['type' => 'string'];
        for ($i = 0; $i < SchemaDefinitionParser::MAX_DEPTH + 1; ++$i) {
            $definition = ['type' => 'list', 'items' => $definition];
        }

        $this->expectException(Client400BadContentException::class);
        $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => ['a' => $definition]]);
    }

    public function testTooManyMimeTypesAreRejected(): void
    {
        $this->expectException(Client400BadContentException::class);
        $this->createParser()->parseDefinition(['mode' => 'auto', 'files' => ['mimeTypes' => array_fill(0, SchemaDefinitionParser::MAX_MIME_TYPES + 1, 'a/b')]]);
    }

    public function testVectorDefaults(): void
    {
        $parsed = $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => ['embedding' => ['type' => 'vector', 'dimensions' => 384]]]);

        $this->assertSame(
            ['type' => 'vector', 'required' => false, 'nullable' => false, 'dimensions' => 384, 'elementType' => 'float', 'similarity' => 'cosine', 'indexed' => true],
            $parsed['properties']['embedding']
        );
    }

    public function testVectorOfBits(): void
    {
        $parsed = $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => ['hash' => ['type' => 'vector', 'dimensions' => 64, 'elementType' => 'bit', 'required' => true, 'indexed' => false]]]);

        $this->assertSame('l2_norm', $parsed['properties']['hash']['similarity']);
        $this->assertFalse($parsed['properties']['hash']['indexed']);
    }

    /**
     * @param array<string, mixed> $property
     */
    #[DataProvider('invalidVectorProvider')]
    public function testInvalidVectors(array $property): void
    {
        $this->expectException(Client400BadContentException::class);

        $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => ['v' => $property]]);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidVectorProvider(): array
    {
        return [
            'no dimensions' => [['type' => 'vector']],
            'zero dimensions' => [['type' => 'vector', 'dimensions' => 0]],
            'too many dimensions' => [['type' => 'vector', 'dimensions' => 4097]],
            'string dimensions' => [['type' => 'vector', 'dimensions' => '3']],
            'unknown element type' => [['type' => 'vector', 'dimensions' => 3, 'elementType' => 'double']],
            'bit not multiple of 8' => [['type' => 'vector', 'dimensions' => 12, 'elementType' => 'bit']],
            'bit with cosine' => [['type' => 'vector', 'dimensions' => 16, 'elementType' => 'bit', 'similarity' => 'cosine']],
            'unknown similarity' => [['type' => 'vector', 'dimensions' => 3, 'similarity' => 'hamming']],
            'indexed no bool' => [['type' => 'vector', 'dimensions' => 3, 'indexed' => 'yes']],
            'dimensions on other type' => [['type' => 'integer', 'dimensions' => 3]],
            'vector as list item' => [['type' => 'list', 'items' => ['type' => 'vector', 'dimensions' => 3]]],
            'raw elasticsearch for vector' => [['type' => 'vector', 'dimensions' => 3, 'elasticsearch' => ['type' => 'keyword']]],
        ];
    }

    public function testRawElasticsearchSettingsAreNormalized(): void
    {
        $parsed = $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => ['tag' => ['type' => 'keyword', 'elasticsearch' => ['type' => 'keyword', 'ignore_above' => 64, 'index' => false]]]]);

        $this->assertSame(['ignore_above' => 64, 'index' => false, 'type' => 'keyword'], $parsed['properties']['tag']['elasticsearch']);
    }

    /**
     * @param array<string, mixed> $property
     */
    #[DataProvider('invalidElasticsearchProvider')]
    public function testDangerousOrInvalidRawElasticsearchSettingsAreRejected(array $property): void
    {
        $this->expectException(Client400BadContentException::class);

        $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => ['p' => $property]]);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidElasticsearchProvider(): array
    {
        $string = ['type' => 'string'];

        return [
            'join' => [['type' => 'object', 'elasticsearch' => ['type' => 'join']]],
            'join on string' => [[...$string, 'elasticsearch' => ['type' => 'join', 'relations' => ['a' => 'b']]]],
            'percolator' => [[...$string, 'elasticsearch' => ['type' => 'percolator']]],
            'nested' => [[...$string, 'elasticsearch' => ['type' => 'nested']]],
            'flattened' => [[...$string, 'elasticsearch' => ['type' => 'flattened']]],
            'runtime' => [[...$string, 'elasticsearch' => ['type' => 'runtime']]],
            'rank feature' => [[...$string, 'elasticsearch' => ['type' => 'rank_feature']]],
            'aggregate metric' => [[...$string, 'elasticsearch' => ['type' => 'aggregate_metric_double']]],
            'dense vector is a schema type' => [[...$string, 'elasticsearch' => ['type' => 'dense_vector']]],
            'script' => [[...$string, 'elasticsearch' => ['type' => 'keyword', 'script' => 'emit(1)']]],
            'on_script' => [[...$string, 'elasticsearch' => ['type' => 'keyword', 'on_script_error' => 'fail']]],
            'copy_to' => [[...$string, 'elasticsearch' => ['type' => 'keyword', 'copy_to' => 'other']]],
            'multi fields' => [[...$string, 'elasticsearch' => ['type' => 'text', 'fields' => ['x' => ['type' => 'keyword']]]]],
            'custom analyzer' => [[...$string, 'elasticsearch' => ['type' => 'text', 'analyzer' => 'my_custom_analyzer']]],
            'wrong type for property' => [['type' => 'integer', 'elasticsearch' => ['type' => 'keyword']]],
            'no type' => [[...$string, 'elasticsearch' => ['index' => false]]],
            'empty' => [[...$string, 'elasticsearch' => []]],
            'list instead of object' => [[...$string, 'elasticsearch' => ['text']]],
            'on object' => [['type' => 'object', 'elasticsearch' => ['type' => 'keyword']]],
            'on list' => [['type' => 'list', 'elasticsearch' => ['type' => 'keyword']]],
            'ignore_above too large' => [[...$string, 'elasticsearch' => ['type' => 'keyword', 'ignore_above' => 99999]]],
            'index not bool' => [[...$string, 'elasticsearch' => ['type' => 'keyword', 'index' => 'no']]],
            'date format unknown' => [['type' => 'datetime', 'elasticsearch' => ['type' => 'date', 'format' => 'yyyy']]],
            'scaled float without factor' => [['type' => 'number', 'elasticsearch' => ['type' => 'scaled_float']]],
            'scaling factor negative' => [['type' => 'number', 'elasticsearch' => ['type' => 'scaled_float', 'scaling_factor' => -1]]],
        ];
    }

    public function testRawElasticsearchSettingsOfListItems(): void
    {
        $parsed = $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => ['tags' => ['type' => 'list', 'items' => ['type' => 'keyword', 'elasticsearch' => ['type' => 'keyword']]]]]);

        $this->assertSame(['type' => 'keyword'], $parsed['properties']['tags']['items']['elasticsearch']);
    }

    public function testRules(): void
    {
        $parsed = $this->createParser()->parseDefinition(['mode' => 'auto', 'rules' => [
            ['name' => 'positive-year', 'expression' => 'document.year > 0', 'description' => 'The year is positive.'],
            ['name' => 'other_rule', 'expression' => 'true'],
        ]]);

        $this->assertSame([
            ['name' => 'positive-year', 'expression' => 'document.year > 0', 'description' => 'The year is positive.'],
            ['name' => 'other_rule', 'expression' => 'true'],
        ], $parsed['rules']);
    }

    public function testNullRulesAreNoRules(): void
    {
        $this->assertSame([], $this->createParser()->parseDefinition(['mode' => 'auto', 'rules' => null])['rules']);
    }

    #[DataProvider('invalidRulesProvider')]
    public function testInvalidRules(mixed $rules): void
    {
        $this->expectException(Client400BadContentException::class);

        $this->createParser()->parseDefinition(['mode' => 'auto', 'rules' => $rules]);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidRulesProvider(): array
    {
        return [
            'no list' => [['a' => ['name' => 'a', 'expression' => 'true']]],
            'string' => ['true'],
            'rule is no object' => [['true']],
            'unknown key' => [[['name' => 'a', 'expression' => 'true', 'severity' => 'high']]],
            'no name' => [[['expression' => 'true']]],
            'invalid name' => [[['name' => '1a', 'expression' => 'true']]],
            'duplicate name' => [[['name' => 'a', 'expression' => 'true'], ['name' => 'a', 'expression' => 'false']]],
            'no expression' => [[['name' => 'a']]],
            'empty expression' => [[['name' => 'a', 'expression' => '  ']]],
            'expression too long' => [[['name' => 'a', 'expression' => str_repeat('1', 101)]]],
            'expression no string' => [[['name' => 'a', 'expression' => true]]],
            'description no string' => [[['name' => 'a', 'expression' => 'true', 'description' => 3]]],
            'too many rules' => [array_map(static fn (int $i): array => ['name' => 'r'.$i, 'expression' => 'true'], range(1, 17))],
        ];
    }

    public function testRulesAreRejectedIfExpressionsAreDisabled(): void
    {
        $this->expectException(Client400BadContentException::class);

        $this->createParser(false)->parseDefinition(['mode' => 'auto', 'rules' => [['name' => 'a', 'expression' => 'true']]]);
    }

    public function testNoRulesAreAllowedIfExpressionsAreDisabled(): void
    {
        $this->assertSame([], $this->createParser(false)->parseDefinition(['mode' => 'auto', 'rules' => []])['rules']);
    }
}
