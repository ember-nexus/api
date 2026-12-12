<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Schema;

use App\Exception\Client400BadContentException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Service\Schema\ElasticsearchPropertySettingsParser;
use App\Service\Schema\EmbeddedExpressionService;
use App\Service\Schema\SchemaDefinitionParser;
use App\Type\Schema\SchemaMode;
use EmberNexusBundle\Service\EmbeddingProviderConfiguration;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 */
#[Small]
#[CoversClass(SchemaDefinitionParser::class)]
class SchemaDefinitionParserTest extends TestCase
{
    use ProphecyTrait;

    /**
     * @param array<int, string> $compileErrors
     */
    private function createParser(int $maxRules = 16, array $compileErrors = [], array $sourceCompileErrors = []): SchemaDefinitionParser
    {
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())->willReturn('http://example.com/error');

        $configuration = $this->prophesize(EmberNexusConfiguration::class);
        $configuration->getExpressionMaxLength()->willReturn(100);
        $configuration->getSchemaMaxRules()->willReturn($maxRules);
        $provider = new EmbeddingProviderConfiguration('test', 'http://tei', 'm', 4);
        $configuration->getEmbeddingProviders()->willReturn(['test' => $provider]);
        $configuration->getEmbeddingProvider('test')->willReturn($provider);
        $configuration->getEmbeddingProvider(Argument::not('test'))->willReturn(null);

        $embeddedExpressionService = $this->prophesize(EmbeddedExpressionService::class);
        $embeddedExpressionService->findCompileErrors(Argument::any())->willReturn($compileErrors);
        $embeddedExpressionService->findEmbeddingSourceCompileErrors(Argument::any())->willReturn($sourceCompileErrors);

        return new SchemaDefinitionParser(new ElasticsearchPropertySettingsParser(new Client400BadContentExceptionFactory($urlGenerator->reveal())), $configuration->reveal(), $embeddedExpressionService->reveal(), new Client400BadContentExceptionFactory($urlGenerator->reveal()));
    }

    public function testMinimalDefinition(): void
    {
        $this->assertSame(
            ['mode' => SchemaMode::AUTO, 'properties' => [], 'files' => null, 'rules' => [], 'placement' => null, 'indices' => null],
            $this->createParser()->parseDefinition(['mode' => 'auto'])
        );
    }

    public function testDefaultPropertiesCanOnlyGetAnIndex(): void
    {
        $parser = $this->createParser();
        $parser->parseDefinition(['mode' => 'partial', 'properties' => ['createdAt' => ['type' => 'datetime', 'index' => 'exact']]]);
        foreach ([['maxLength' => 10], ['type' => 'string'], ['required' => true]] as $redefinition) {
            try {
                $parser->parseDefinition(['mode' => 'partial', 'properties' => ['createdAt' => $redefinition]]);
                $this->fail('Expected the redefinition to be rejected.');
            } catch (Client400BadContentException $exception) {
                $this->assertStringStartsWith('properties.createdAt: the property is set by the API', (string) $exception->getDetail());
            }
        }
    }

    public function testPropertiesAreNormalized(): void
    {
        $parsed = $this->createParser()->parseDefinition([
            'mode' => 'strict',
            'properties' => [
                'title' => ['type' => 'string'],
                'year' => ['type' => 'integer', 'required' => true],
            ],
        ]);

        $this->assertSame(SchemaMode::STRICT, $parsed['mode']);
        $this->assertSame(['type' => 'string', 'required' => false], $parsed['properties']['title']);
        $this->assertSame(['type' => 'integer', 'required' => true], $parsed['properties']['year']);
    }

    public function testTextOfTheDefinitionIsNormalizedToNfc(): void
    {
        $parsed = $this->createParser()->parseDefinition([
            'mode' => 'strict',
            'properties' => [
                'color' => ['type' => 'string', 'enum' => ["cafe\u{0301}", 'plain']],
            ],
        ]);

        $this->assertSame(["caf\u{00E9}", 'plain'], $parsed['properties']['color']['enum']);
    }

    public function testKeysWhichCollideAfterNormalizationAreABadRequest(): void
    {
        $this->expectException(Client400BadContentException::class);
        $this->createParser()->parseDefinition([
            'mode' => 'strict',
            'properties' => [
                "caf\u{00E9}" => ['type' => 'string'],
                "cafe\u{0301}" => ['type' => 'integer'],
            ],
        ]);
    }

    public function testNestedObjectsAndLists(): void
    {
        $parsed = $this->createParser()->parseDefinition([
            'mode' => 'partial',
            'properties' => [
                'address' => ['type' => 'object', 'properties' => ['city' => ['type' => 'string', 'required' => true]]],
                'emptyObject' => ['type' => 'object', 'properties' => []],
                'tags' => ['type' => 'list', 'items' => ['type' => 'string', 'required' => true]],
                'matrix' => ['type' => 'list', 'items' => ['type' => 'list', 'items' => ['type' => 'number']]],
            ],
        ]);

        $this->assertSame(['type' => 'string', 'required' => true], $parsed['properties']['address']['properties']['city']);
        $this->assertArrayNotHasKey('properties', $parsed['properties']['emptyObject']);
        $this->assertSame(['type' => 'string', 'nullable' => false], $parsed['properties']['tags']['items'], 'list elements are never optional');
        $this->assertSame('number', $parsed['properties']['matrix']['items']['items']['type']);
    }

    public function testNullableIsOnlyKnownForListItems(): void
    {
        $parsed = $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => [
            'tags' => ['type' => 'list', 'items' => ['type' => 'string', 'nullable' => true]],
        ]]);

        $this->assertSame(['type' => 'string', 'nullable' => true], $parsed['properties']['tags']['items']);
    }

    /**
     * @param array<string, mixed> $property
     */
    #[DataProvider('nullableOutsideOfListItemsProvider')]
    public function testNullableOutsideOfListItemsIsRejected(array $property): void
    {
        try {
            $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => ['a' => $property]]);
            $this->fail('Expected nullable to be rejected.');
        } catch (Client400BadContentException $exception) {
            $this->assertMatchesRegularExpression('/^properties\.a\.(?:[a-zA-Z.]+\.)?nullable: unknown property/', $exception->getDetail());
        }
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function nullableOutsideOfListItemsProvider(): array
    {
        return [
            'property' => [['type' => 'string', 'nullable' => true]],
            'nested property' => [['type' => 'object', 'properties' => ['b' => ['type' => 'string', 'nullable' => false]]]],
            'additional properties' => [['type' => 'object', 'additionalProperties' => ['type' => 'string', 'nullable' => true]]],
            'list' => [['type' => 'list', 'nullable' => true]],
        ];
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
        yield 'unknown top level property' => [['mode' => 'auto', 'severity' => []], 'severity: unknown property'];
        yield 'properties is a list' => [['mode' => 'partial', 'properties' => [['type' => 'string']]], 'object which maps property names'];
        yield 'properties is a string' => [['mode' => 'partial', 'properties' => 'x'], 'object which maps property names'];
        yield 'auto with properties' => [['mode' => 'auto', 'properties' => ['a' => ['type' => 'string']]], "mode 'auto' does not define properties"];
        yield 'property name starts with underscore' => [['mode' => 'partial', 'properties' => ['_a' => ['type' => 'string']]], 'is invalid'];
        yield 'property name with space' => [['mode' => 'partial', 'properties' => ['a b' => ['type' => 'string']]], 'is invalid'];
        yield 'reserved property name' => [['mode' => 'partial', 'properties' => ['id' => ['type' => 'string']]], 'is invalid'];
        yield 'definition is a string' => [['mode' => 'partial', 'properties' => ['a' => 'string']], 'object with the property type'];
        yield 'definition without type' => [['mode' => 'partial', 'properties' => ['a' => ['required' => true]]], 'one of boolean'];
        yield 'unknown type' => [['mode' => 'partial', 'properties' => ['a' => ['type' => 'uuid']]], 'one of boolean'];
        yield 'unknown definition key' => [['mode' => 'partial', 'properties' => ['a' => ['type' => 'string', 'min' => 1]]], 'properties.a.min: unknown property'];
        yield 'required is not a boolean' => [['mode' => 'partial', 'properties' => ['a' => ['type' => 'string', 'required' => 'yes']]], 'boolean'];
        yield 'nested properties of a string' => [['mode' => 'partial', 'properties' => ['a' => ['type' => 'string', 'properties' => []]]], 'only allowed for the type object'];
        yield 'items of an object' => [['mode' => 'partial', 'properties' => ['a' => ['type' => 'object', 'items' => ['type' => 'string']]]], 'only allowed for the type list'];
        yield 'nested properties are not an object' => [['mode' => 'partial', 'properties' => ['a' => ['type' => 'object', 'properties' => 'x']]], 'object which maps property names'];
        yield 'invalid items' => [['mode' => 'partial', 'properties' => ['a' => ['type' => 'list', 'items' => 'x']]], 'object with the property type'];
        yield 'files is a string' => [['mode' => 'auto', 'files' => 'x'], 'object with the optional properties'];
        yield 'unknown files key' => [['mode' => 'auto', 'files' => ['limit' => 1]], 'files.limit: unknown property'];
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

    public function testTheNumberOfPropertiesIsNotLimited(): void
    {
        $properties = [];
        for ($i = 0; $i < 1500; ++$i) {
            $properties['p'.$i] = ['type' => 'string'];
        }

        $parsed = $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => $properties]);

        $this->assertCount(1500, $parsed['properties']);
    }

    public function testDeepNestingIsNotLimitedByTheApi(): void
    {
        $definition = ['type' => 'string'];
        for ($i = 0; $i < 30; ++$i) {
            $definition = 0 === $i % 2 ? ['type' => 'object', 'properties' => ['a' => $definition]] : ['type' => 'list', 'items' => $definition];
        }

        $parsed = $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => ['a' => $definition]]);

        $this->assertSame('list', $parsed['properties']['a']['type']);
    }

    public function testTheNumberOfRulesIsConfigurable(): void
    {
        $parser = $this->createParser(1);

        $this->assertCount(1, $parser->parseDefinition(['mode' => 'partial', 'rules' => [['name' => 'a', 'expression' => 'true']]])['rules']);
        $this->expectException(Client400BadContentException::class);
        $parser->parseDefinition(['mode' => 'partial', 'rules' => [['name' => 'a', 'expression' => 'true'], ['name' => 'b', 'expression' => 'true']]]);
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
            ['type' => 'vector', 'required' => false, 'dimensions' => 384, 'elementType' => 'float', 'similarity' => 'cosine', 'visibility' => 'hidden'],
            $parsed['properties']['embedding']
        );
    }

    /**
     * @param array<string, mixed>        $property
     * @param string|array<string, mixed> $expected
     */
    #[DataProvider('validIndexProvider')]
    public function testIndexSetting(array $property, string|array $expected): void
    {
        $parsed = $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => ['a' => $property]]);

        $this->assertSame($expected, $parsed['properties']['a']['index']);
    }

    /**
     * @return array<string, array{array<string, mixed>, string|array<string, mixed>}>
     */
    public static function validIndexProvider(): array
    {
        return [
            'exact keyword' => [['type' => 'string', 'index' => 'exact'], 'exact'],
            'exact string' => [['type' => 'string', 'index' => 'exact'], 'exact'],
            'fulltext string' => [['type' => 'string', 'index' => 'fulltext'], 'fulltext'],
            'vector' => [['type' => 'vector', 'dimensions' => 3, 'index' => 'vector'], 'vector'],
            'several intents' => [['type' => 'string', 'index' => ['exact', 'fulltext']], ['exact', 'fulltext']],
            'several intents per database' => [['type' => 'string', 'index' => ['default' => ['exact'], 'elasticsearch' => ['exact', 'fulltext']]], ['default' => ['exact'], 'elasticsearch' => ['exact', 'fulltext']]],
            'per database' => [['type' => 'string', 'index' => ['default' => 'exact', 'neo4j' => false]], ['default' => 'exact', 'neo4j' => false]],
            'only one database' => [['type' => 'string', 'index' => ['neo4j' => 'fulltext']], ['neo4j' => 'fulltext']],
        ];
    }

    public function testNestedPropertiesCanBeIndexed(): void
    {
        $parsed = $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => [
            'address' => ['type' => 'object', 'properties' => [
                'city' => ['type' => 'string', 'index' => ['exact', 'fulltext']],
                'location' => ['type' => 'point', 'index' => 'geo'],
            ]],
            'authors' => ['type' => 'list', 'items' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string', 'index' => ['default' => 'exact', 'elasticsearch' => 'exact']]]]],
            'tags' => ['type' => 'list', 'items' => ['type' => 'string', 'index' => ['mongodb' => 'exact']]],
            'spot' => ['type' => 'point', 'storage' => 'graph', 'index' => ['neo4j' => 'geo']],
        ]]);

        $this->assertSame(['exact', 'fulltext'], $parsed['properties']['address']['properties']['city']['index']);
        $this->assertSame('geo', $parsed['properties']['address']['properties']['location']['index']);
        $this->assertSame(['mongodb' => 'exact'], $parsed['properties']['tags']['items']['index']);
    }

    /**
     * @param array<string, mixed> $property
     */
    #[DataProvider('invalidIndexProvider')]
    public function testInvalidIndexSettingIsRejected(array $property): void
    {
        $this->expectException(Client400BadContentException::class);
        $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => ['a' => $property]]);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidIndexProvider(): array
    {
        return [
            'unknown intent' => [['type' => 'string', 'index' => 'fast']],
            'boolean setting' => [['type' => 'string', 'index' => true]],
            'empty object' => [['type' => 'string', 'index' => []]],
            'empty list' => [['type' => 'string', 'index' => []]],
            'list with duplicates' => [['type' => 'string', 'index' => ['exact', 'exact']]],
            'list with no intent' => [['type' => 'string', 'index' => ['exact', 5]]],
            'nested list' => [['type' => 'string', 'index' => [['exact']]]],
            'unknown database' => [['type' => 'string', 'index' => ['memgraph' => 'exact']]],
            'database value no intent' => [['type' => 'string', 'index' => ['neo4j' => 5]]],
            'intent for other type' => [['type' => 'integer', 'index' => 'fulltext']],
            'object is not indexed' => [['type' => 'object', 'index' => 'exact']],
            'vector with exact' => [['type' => 'vector', 'dimensions' => 3, 'index' => 'exact']],
            'database without the intent' => [['type' => 'string', 'index' => ['mongodb' => 'vector']]],
            'database list without the intent' => [['type' => 'string', 'index' => ['neo4j' => ['exact', 'vector']]]],
            'vector in neo4j' => [['type' => 'vector', 'dimensions' => 3, 'index' => ['neo4j' => 'vector']]],
            'nested index in neo4j' => [['type' => 'object', 'properties' => ['b' => ['type' => 'string', 'index' => ['neo4j' => 'exact']]]]],
            'index of further properties' => [['type' => 'object', 'additionalProperties' => ['type' => 'string', 'index' => 'exact']]],
            'neo4j index of a property in mongodb' => [['type' => 'string', 'storage' => 'document', 'index' => ['neo4j' => 'exact']]],
            'mongodb index of a property in neo4j' => [['type' => 'string', 'storage' => 'graph', 'index' => ['mongodb' => 'exact']]],
            'neo4j geo index of a point in mongodb' => [['type' => 'point', 'index' => ['neo4j' => 'geo']]],
            'neo4j geo index of a polygon' => [['type' => 'polygon', 'index' => ['neo4j' => 'geo']]],
        ];
    }

    public function testVectorsInObjectsCanBeIndexed(): void
    {
        $parsed = $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => ['a' => ['type' => 'object', 'properties' => ['v' => ['type' => 'vector', 'dimensions' => 3, 'index' => 'vector']]]]]);

        $this->assertSame('vector', $parsed['properties']['a']['properties']['v']['index']);
    }

    public function testVectorOfBits(): void
    {
        $parsed = $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => ['hash' => ['type' => 'vector', 'dimensions' => 64, 'elementType' => 'bit', 'required' => true]]]);

        $this->assertSame('l2_norm', $parsed['properties']['hash']['similarity']);
        $this->assertArrayNotHasKey('index', $parsed['properties']['hash']);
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
            'string dimensions' => [['type' => 'vector', 'dimensions' => '3']],
            'unknown element type' => [['type' => 'vector', 'dimensions' => 3, 'elementType' => 'double']],
            'bit not multiple of 8' => [['type' => 'vector', 'dimensions' => 12, 'elementType' => 'bit']],
            'bit with cosine' => [['type' => 'vector', 'dimensions' => 16, 'elementType' => 'bit', 'similarity' => 'cosine']],
            'unknown similarity' => [['type' => 'vector', 'dimensions' => 3, 'similarity' => 'hamming']],
            'indexed is gone' => [['type' => 'vector', 'dimensions' => 3, 'indexed' => true]],
            'unknown index intent' => [['type' => 'vector', 'dimensions' => 3, 'index' => 'fast']],
            'dimensions on other type' => [['type' => 'integer', 'dimensions' => 3]],
            'vector as list item' => [['type' => 'list', 'items' => ['type' => 'vector', 'dimensions' => 3]]],
            'raw elasticsearch for vector' => [['type' => 'vector', 'dimensions' => 3, 'elasticsearch' => ['type' => 'keyword']]],
        ];
    }

    public function testRawElasticsearchSettingsAreNormalized(): void
    {
        $parsed = $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => ['tag' => ['type' => 'string', 'elasticsearch' => ['type' => 'keyword', 'ignore_above' => 64, 'index' => false]]]]);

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
            'multi fields' => [[...$string, 'elasticsearch' => ['type' => 'keyword', 'fields' => ['x' => ['type' => 'keyword']]]]],
            'custom analyzer' => [[...$string, 'elasticsearch' => ['type' => 'keyword', 'analyzer' => 'my_custom_analyzer']]],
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
        $parsed = $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => ['tags' => ['type' => 'list', 'items' => ['type' => 'string', 'elasticsearch' => ['type' => 'keyword']]]]]);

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

    public function testRulesWhichDoNotCompileAreRejected(): void
    {
        try {
            $this->createParser(compileErrors: [1 => 'unexpected token'])->parseDefinition(['mode' => 'auto', 'rules' => [
                ['name' => 'fine', 'expression' => 'true'],
                ['name' => 'broken', 'expression' => 'true +'],
            ]]);
            $this->fail('Expected the rule to be rejected.');
        } catch (Client400BadContentException $exception) {
            $this->assertStringStartsWith("rules[1].expression: the expression of the rule 'broken' does not compile: unexpected token", $exception->getDetail());
        }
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

    public function testAdditionalPropertiesAreParsed(): void
    {
        $parsed = $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => [
            'open' => ['type' => 'object', 'additionalProperties' => true],
            'closed' => ['type' => 'object', 'additionalProperties' => false],
            'typed' => ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'required' => true]],
            'deep' => ['type' => 'object', 'properties' => ['inner' => ['type' => 'object', 'additionalProperties' => ['type' => 'list', 'items' => ['type' => 'integer']]]]],
        ]]);

        $this->assertTrue($parsed['properties']['open']['additionalProperties'], 'kept, it is not the default of strict schemas');
        $this->assertFalse($parsed['properties']['closed']['additionalProperties']);
        $this->assertSame(['type' => 'string'], $parsed['properties']['typed']['additionalProperties']);
        $this->assertSame('integer', $parsed['properties']['deep']['properties']['inner']['additionalProperties']['items']['type']);
    }

    /**
     * @param array<string, mixed> $property
     */
    #[DataProvider('invalidAdditionalPropertiesProvider')]
    public function testInvalidAdditionalPropertiesAreRejected(array $property): void
    {
        $this->expectException(Client400BadContentException::class);
        $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => ['a' => $property]]);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidAdditionalPropertiesProvider(): array
    {
        return [
            'on other type' => [['type' => 'string', 'additionalProperties' => false]],
            'on lists' => [['type' => 'list', 'additionalProperties' => false]],
            'string value' => [['type' => 'object', 'additionalProperties' => 'yes']],
            'list value' => [['type' => 'object', 'additionalProperties' => []]],
            'unknown type' => [['type' => 'object', 'additionalProperties' => ['type' => 'uuid']]],
            'objects' => [['type' => 'object', 'additionalProperties' => ['type' => 'object']]],
            'vectors' => [['type' => 'object', 'additionalProperties' => ['type' => 'vector', 'dimensions' => 3]]],
            'unknown key' => [['type' => 'object', 'additionalProperties' => ['type' => 'string', 'foo' => 1]]],
        ];
    }

    public function testElementIdsCanBeIndexedExactly(): void
    {
        $parsed = $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => ['ref' => ['type' => 'elementId', 'index' => 'exact']]]);

        $this->assertSame('elementId', $parsed['properties']['ref']['type']);
        $this->assertSame('exact', $parsed['properties']['ref']['index']);
    }

    public function testElementIdsCanNotBeFullTextIndexed(): void
    {
        $this->expectException(Client400BadContentException::class);
        $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => ['ref' => ['type' => 'elementId', 'index' => 'fulltext']]]);
    }

    public function testGeoTypesAreParsedWithTheirDimensions(): void
    {
        $parsed = $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => [
            'a' => ['type' => 'point'],
            'b' => ['type' => 'point', 'dimensions' => 3],
            'c' => ['type' => 'linestring'],
            'd' => ['type' => 'polygon', 'dimensions' => 2],
        ]]);

        $this->assertSame(2, $parsed['properties']['a']['dimensions']);
        $this->assertSame(3, $parsed['properties']['b']['dimensions']);
        $this->assertSame('linestring', $parsed['properties']['c']['type']);
        $this->assertSame('polygon', $parsed['properties']['d']['type']);
    }

    /**
     * @param array<string, mixed> $property
     */
    #[DataProvider('invalidGeoDefinitionProvider')]
    public function testInvalidGeoDefinitionsAreRejected(array $property): void
    {
        $this->expectException(Client400BadContentException::class);
        $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => ['a' => $property]]);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidGeoDefinitionProvider(): array
    {
        return [
            'line is no type' => [['type' => 'line']],
            'dimensions 4' => [['type' => 'point', 'dimensions' => 4]],
            'dimensions string' => [['type' => 'point', 'dimensions' => '2']],
            'element type' => [['type' => 'point', 'elementType' => 'float']],
            'index' => [['type' => 'point', 'index' => 'exact']],
            'raw elasticsearch settings' => [['type' => 'polygon', 'elasticsearch' => ['type' => 'keyword']]],
        ];
    }

    public function testGeoIndexAndFormatAreParsed(): void
    {
        $parsed = $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => [
            'a' => ['type' => 'point', 'index' => 'geo'],
            'b' => ['type' => 'polygon', 'index' => ['mongodb' => 'geo']],
            'c' => ['type' => 'multipolygon', 'dimensions' => 3, 'index' => 'geo'],
        ]]);

        $this->assertSame('geo', $parsed['properties']['a']['index']);
        $this->assertSame(['mongodb' => 'geo'], $parsed['properties']['b']['index']);
        $this->assertSame(3, $parsed['properties']['c']['dimensions']);
    }

    /**
     * @param array<string, mixed> $property
     */
    #[DataProvider('invalidGeoSettingsProvider')]
    public function testInvalidGeoSettingsAreRejected(array $property): void
    {
        $this->expectException(Client400BadContentException::class);
        $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => ['a' => $property]]);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidGeoSettingsProvider(): array
    {
        return [
            'geo index for strings' => [['type' => 'string', 'index' => 'geo']],
            'geo index in neo4j' => [['type' => 'point', 'index' => ['neo4j' => 'geo']]],
            'geo index in elasticsearch' => [['type' => 'point', 'index' => ['elasticsearch' => 'geo']]],
            'format is no longer a setting' => [['type' => 'point', 'format' => 'wkt']],
            'polygon in neo4j' => [['type' => 'polygon', 'storage' => 'graph']],
            'linestring in neo4j' => [['type' => 'linestring', 'storage' => 'graph']],
            'multipoint in neo4j' => [['type' => 'multipoint', 'storage' => 'graph']],
            'multilinestring in neo4j' => [['type' => 'multilinestring', 'storage' => 'graph']],
            'multipolygon in neo4j' => [['type' => 'multipolygon', 'storage' => 'graph']],
            'storage in elasticsearch' => [['type' => 'point', 'storage' => 'elasticsearch']],
        ];
    }

    public function testPlacementOfTypesAndPropertiesIsParsed(): void
    {
        $parsed = $this->createParser()->parseDefinition(['mode' => 'partial', 'placement' => ['roles' => ['geo' => 'document', 'scalar' => 'graph'], 'search' => false], 'properties' => [
            'a' => ['type' => 'point', 'storage' => 'graph'],
            'b' => ['type' => 'string', 'search' => false],
            'c' => ['type' => 'object', 'storage' => 'document', 'search' => true],
        ]]);

        $this->assertSame(['roles' => ['geo' => 'document', 'scalar' => 'graph'], 'search' => false], $parsed['placement']);
        $this->assertSame('graph', $parsed['properties']['a']['storage']);
        $this->assertFalse($parsed['properties']['b']['search']);
        $this->assertTrue($parsed['properties']['c']['search']);
    }

    public function testProductNamesOfStorageGetAHint(): void
    {
        try {
            $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => ['a' => ['type' => 'string', 'storage' => 'mongodb']]]);
            $this->fail('expected an exception');
        } catch (Client400BadContentException $exception) {
            $this->assertStringContainsString("use 'document' instead of 'mongodb'", $exception->getDetail() ?? '');
        }
    }

    public function testVisibilityIsNormalized(): void
    {
        $parsed = $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => [
            'plain' => ['type' => 'string'],
            'explicitPublic' => ['type' => 'string', 'visibility' => 'public'],
            'secret' => ['type' => 'string', 'visibility' => 'hidden'],
            'embedding' => ['type' => 'vector', 'dimensions' => 3],
            'shownEmbedding' => ['type' => 'vector', 'dimensions' => 3, 'visibility' => 'public'],
        ]]);

        $this->assertArrayNotHasKey('visibility', $parsed['properties']['plain']);
        $this->assertArrayNotHasKey('visibility', $parsed['properties']['explicitPublic']);
        $this->assertSame('hidden', $parsed['properties']['secret']['visibility']);
        $this->assertSame('hidden', $parsed['properties']['embedding']['visibility']);
        $this->assertSame('public', $parsed['properties']['shownEmbedding']['visibility']);
    }

    /**
     * @param array<string, mixed> $property
     */
    #[DataProvider('invalidVisibilityProvider')]
    public function testInvalidVisibilityIsRejected(array $property): void
    {
        $this->expectException(Client400BadContentException::class);
        $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => ['a' => $property]]);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidVisibilityProvider(): array
    {
        return [
            'unknown value' => [['type' => 'string', 'visibility' => 'secret']],
            'not a string' => [['type' => 'string', 'visibility' => true]],
            'nested property' => [['type' => 'object', 'properties' => ['b' => ['type' => 'string', 'visibility' => 'hidden']]]],
            'additional properties' => [['type' => 'object', 'additionalProperties' => ['type' => 'string', 'visibility' => 'hidden']]],
            'list items' => [['type' => 'list', 'items' => ['type' => 'string', 'visibility' => 'hidden']]],
        ];
    }

    public function testPlacementWhichChangesNothingIsNull(): void
    {
        $this->assertNull($this->createParser()->parseDefinition(['mode' => 'auto', 'placement' => []])['placement']);
        $this->assertNull($this->createParser()->parseDefinition(['mode' => 'auto', 'placement' => ['roles' => []]])['placement']);
        $this->assertNull($this->createParser()->parseDefinition(['mode' => 'auto', 'placement' => null])['placement']);
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('invalidPlacementProvider')]
    public function testInvalidPlacementIsRejected(array $body): void
    {
        $this->expectException(Client400BadContentException::class);
        $this->createParser()->parseDefinition(['mode' => 'partial', ...$body]);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidPlacementProvider(): array
    {
        return [
            'placement is a list' => [['placement' => ['roles']]],
            'unknown key' => [['placement' => ['database' => 'neo4j']]],
            'roles as list' => [['placement' => ['roles' => ['scalar']]]],
            'unknown role' => [['placement' => ['roles' => ['numbers' => 'neo4j']]]],
            'unknown database' => [['placement' => ['roles' => ['scalar' => 'memgraph']]]],
            'structured in neo4j' => [['placement' => ['roles' => ['structured' => 'graph']]]],
            'text in neo4j' => [['placement' => ['roles' => ['text' => 'graph']]]],
            'search as string' => [['placement' => ['search' => 'no']]],
            'product name as storage' => [['properties' => ['a' => ['type' => 'string', 'storage' => 'neo4j']]]],
            'product name mongodb as storage' => [['properties' => ['a' => ['type' => 'string', 'storage' => 'mongodb']]]],
            'product name as role value' => [['placement' => ['roles' => ['scalar' => 'neo4j']]]],
            'search is no primary database' => [['placement' => ['roles' => ['scalar' => 'search']]]],
            'storage unknown' => [['properties' => ['a' => ['type' => 'string', 'storage' => 'redis']]]],
            'storage as list' => [['properties' => ['a' => ['type' => 'string', 'storage' => ['neo4j']]]]],
            'object in neo4j' => [['properties' => ['a' => ['type' => 'object', 'storage' => 'graph']]]],
            'list in neo4j' => [['properties' => ['a' => ['type' => 'list', 'storage' => 'graph']]]],
            'search as number' => [['properties' => ['a' => ['type' => 'string', 'search' => 1]]]],
            'stored in elasticsearch' => [['properties' => ['a' => ['type' => 'string', 'storage' => 'elasticsearch']]]],
            'geo in neo4j' => [['placement' => ['roles' => ['geo' => 'graph']]]],
            'role in elasticsearch' => [['placement' => ['roles' => ['structured' => 'elasticsearch']]]],
            'storage in nested properties' => [['properties' => ['a' => ['type' => 'object', 'properties' => ['b' => ['type' => 'string', 'storage' => 'graph']]]]]],
            'search in list items' => [['properties' => ['a' => ['type' => 'list', 'items' => ['type' => 'string', 'search' => false]]]]],
            'storage in additional properties' => [['properties' => ['a' => ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'storage' => 'graph']]]]],
        ];
    }

    public function testGraphStringsMayUseTheLongestLengthWhichGraphAllows(): void
    {
        $parsed = $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => ['a' => ['type' => 'string', 'storage' => 'graph', 'maxLength' => 1024]]]);

        $this->assertSame(1024, $parsed['properties']['a']['maxLength']);
    }

    public function testAPropertyNamedAdditionalPropertiesCanBeIndexed(): void
    {
        $parsed = $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => [
            'additionalProperties' => ['type' => 'string', 'index' => 'exact'],
            'nested' => ['type' => 'object', 'properties' => ['additionalProperties' => ['type' => 'string', 'index' => 'exact']]],
        ]]);

        $this->assertArrayHasKey('index', $parsed['properties']['additionalProperties']);
        $this->assertArrayHasKey('index', $parsed['properties']['nested']['properties']['additionalProperties']);
    }

    public function testMaxLengthOfStringsIsParsed(): void
    {
        $parsed = $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => ['a' => ['type' => 'string', 'maxLength' => 64]]]);

        $this->assertSame(64, $parsed['properties']['a']['maxLength']);
    }

    /**
     * @param array<string, mixed> $definition
     */
    #[DataProvider('invalidMaxLengthProvider')]
    public function testInvalidMaxLengthIsRejected(array $definition): void
    {
        $this->expectException(Client400BadContentException::class);
        $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => ['a' => $definition]]);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidMaxLengthProvider(): array
    {
        return [
            'zero' => [['type' => 'string', 'maxLength' => 0]],
            'negative' => [['type' => 'string', 'maxLength' => -3]],
            'string' => [['type' => 'string', 'maxLength' => '10']],
            'float' => [['type' => 'string', 'maxLength' => 1.5]],
            'other type' => [['type' => 'integer', 'maxLength' => 10]],
            'removed type keyword' => [['type' => 'keyword']],
            'removed type text' => [['type' => 'text']],
            'longer than graph allows' => [['type' => 'string', 'storage' => 'graph', 'maxLength' => 1025]],
        ];
    }

    public function testEnumOfStringsIsParsed(): void
    {
        $parsed = $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => [
            'status' => ['type' => 'string', 'enum' => ['draft', 'published'], 'index' => 'exact'],
            'tags' => ['type' => 'list', 'items' => ['type' => 'string', 'enum' => ['a', 'b']]],
        ]]);

        $this->assertSame(['draft', 'published'], $parsed['properties']['status']['enum']);
        $this->assertSame(['a', 'b'], $parsed['properties']['tags']['items']['enum']);
    }

    /**
     * @param array<string, mixed> $definition
     */
    #[DataProvider('invalidEnumProvider')]
    public function testInvalidEnumIsRejected(array $definition): void
    {
        $this->expectException(Client400BadContentException::class);
        $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => ['a' => $definition]]);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidEnumProvider(): array
    {
        return [
            'empty' => [['type' => 'string', 'enum' => []]],
            'no list' => [['type' => 'string', 'enum' => 'draft']],
            'object' => [['type' => 'string', 'enum' => ['a' => 'draft']]],
            'non-string value' => [['type' => 'string', 'enum' => ['draft', 1]]],
            'null value' => [['type' => 'string', 'enum' => ['draft', null]]],
            'duplicate' => [['type' => 'string', 'enum' => ['draft', 'draft']]],
            'longer than maxLength' => [['type' => 'string', 'maxLength' => 3, 'enum' => ['abc', 'abcd']]],
            'other type' => [['type' => 'integer', 'enum' => [1, 2]]],
        ];
    }

    public function testRawNeo4jIndicesAreParsed(): void
    {
        $parsed = $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => [
            'title' => ['type' => 'string', 'neo4j' => ['type' => 'text']],
            'year' => ['type' => 'integer', 'neo4j' => ['type' => 'range', 'options' => ['indexProvider' => 'range-1.0']]],
            'where' => ['type' => 'point', 'storage' => 'graph', 'neo4j' => ['type' => 'point']],
        ], 'indices' => ['neo4j' => [
            ['name' => 'byYear', 'type' => 'range', 'properties' => ['year', 'title']],
            ['name' => 'search', 'type' => 'fulltext', 'properties' => ['title'], 'options' => ['indexConfig' => ['fulltext.analyzer' => 'english', 'fulltext.eventually_consistent' => true]]],
        ]]]);

        $this->assertSame(['type' => 'text'], $parsed['properties']['title']['neo4j']);
        $this->assertSame(['type' => 'range', 'options' => ['indexProvider' => 'range-1.0']], $parsed['properties']['year']['neo4j']);
        $this->assertSame(['name' => 'byYear', 'type' => 'range', 'properties' => ['year', 'title']], $parsed['indices']['neo4j'][0]);
        $this->assertSame(['indexConfig' => ['fulltext.analyzer' => 'english', 'fulltext.eventually_consistent' => true]], $parsed['indices']['neo4j'][1]['options']);
        $this->assertNull($this->createParser()->parseDefinition(['mode' => 'partial', 'indices' => ['neo4j' => []]])['indices']);
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('invalidRawNeo4jIndexProvider')]
    public function testInvalidRawNeo4jIndicesAreRejected(array $body): void
    {
        $this->expectException(Client400BadContentException::class);
        $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => ['title' => ['type' => 'string'], 'meta' => ['type' => 'object'], 'stored' => ['type' => 'string', 'storage' => 'document']], ...$body]);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidRawNeo4jIndexProvider(): array
    {
        $composite = static fn (array $index): array => ['indices' => ['neo4j' => [[...['name' => 'a', 'type' => 'range', 'properties' => ['title']], ...$index]]]];

        return [
            'unknown type' => [$composite(['type' => 'vector'])],
            'unknown database' => [['indices' => ['mongodb' => []]]],
            'indices as list' => [['indices' => [['name' => 'a']]]],
            'invalid name' => [$composite(['name' => '1a'])],
            'duplicate name' => [['indices' => ['neo4j' => [['name' => 'a', 'type' => 'range', 'properties' => ['title']], ['name' => 'a', 'type' => 'range', 'properties' => ['title']]]]]],
            'unknown property' => [$composite(['properties' => ['nope']])],
            'no properties' => [$composite(['properties' => []])],
            'duplicate properties' => [$composite(['properties' => ['title', 'title']])],
            'property not in neo4j' => [$composite(['properties' => ['meta']])],
            'property stored in mongodb' => [$composite(['properties' => ['stored']])],
            'text index on two properties' => [['properties' => ['title' => ['type' => 'string'], 'other' => ['type' => 'string']], 'indices' => ['neo4j' => [['name' => 'a', 'type' => 'text', 'properties' => ['title', 'other']]]]]],
            'unknown option' => [$composite(['options' => ['analyzer' => 'english']])],
            'invalid option value' => [$composite(['options' => ['indexConfig' => ['a' => ['b' => 'c']]]])],
            'text index of integer' => [['properties' => ['year' => ['type' => 'integer', 'neo4j' => ['type' => 'text']]]]],
            'point index of string' => [['properties' => ['year' => ['type' => 'string', 'neo4j' => ['type' => 'point']]]]],
            'raw index in nested property' => [['properties' => ['meta' => ['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'neo4j' => ['type' => 'text']]]]]]],
            'unknown key of property index' => [['properties' => ['title' => ['type' => 'string', 'neo4j' => ['type' => 'text', 'name' => 'x']]]]],
        ];
    }

    public function testEmbeddingsTakeTheDimensionsOfTheirProvider(): void
    {
        $parsed = $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => [
            'summary' => ['type' => 'vector', 'embedding' => ['provider' => 'test', 'source' => 'document.title'], 'index' => 'vector'],
        ]]);

        $this->assertSame(
            ['type' => 'vector', 'required' => false, 'dimensions' => 4, 'elementType' => 'float', 'similarity' => 'cosine', 'embedding' => ['provider' => 'test', 'source' => 'document.title'], 'visibility' => 'hidden', 'index' => 'vector'],
            $parsed['properties']['summary']
        );
    }

    public function testEmbeddingsCanRepeatMatchingSettings(): void
    {
        $parsed = $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => [
            'summary' => ['type' => 'vector', 'dimensions' => 4, 'elementType' => 'float', 'similarity' => 'dot_product', 'embedding' => ['provider' => 'test', 'source' => 'document.title']],
        ]]);

        $this->assertSame(4, $parsed['properties']['summary']['dimensions']);
        $this->assertSame('dot_product', $parsed['properties']['summary']['similarity']);
    }

    public static function invalidEmbeddingProvider(): array
    {
        return [
            'unknown provider' => [['type' => 'vector', 'embedding' => ['provider' => 'other', 'source' => 'document.a']], 'one of test'],
            'no provider' => [['type' => 'vector', 'embedding' => ['source' => 'document.a']], 'provider'],
            'no source' => [['type' => 'vector', 'embedding' => ['provider' => 'test']], 'source'],
            'empty source' => [['type' => 'vector', 'embedding' => ['provider' => 'test', 'source' => ' ']], 'source'],
            'too long source' => [['type' => 'vector', 'embedding' => ['provider' => 'test', 'source' => str_repeat('a', 101)]], 'at most 100 characters'],
            'unknown key' => [['type' => 'vector', 'embedding' => ['provider' => 'test', 'source' => 'a', 'model' => 'x']], 'unknown property'],
            'list' => [['type' => 'vector', 'embedding' => ['test']], 'object with the properties provider and source'],
            'other dimensions' => [['type' => 'vector', 'dimensions' => 3, 'embedding' => ['provider' => 'test', 'source' => 'a']], 'must be 4'],
            'bytes' => [['type' => 'vector', 'elementType' => 'byte', 'embedding' => ['provider' => 'test', 'source' => 'a']], 'must be float'],
            'no vector' => [['type' => 'string', 'embedding' => ['provider' => 'test', 'source' => 'a']], 'only allowed for the type vector'],
        ];
    }

    #[DataProvider('invalidEmbeddingProvider')]
    public function testInvalidEmbeddingsAreRejected(array $definition, string $message): void
    {
        try {
            $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => ['summary' => $definition]]);
            $this->fail('Exception expected.');
        } catch (Client400BadContentException $exception) {
            $this->assertStringContainsString($message, (string) $exception->getDetail());
        }
    }

    public function testEmbeddingsAreOnlyAvailableAtTheTopLevel(): void
    {
        $this->expectException(Client400BadContentException::class);
        $this->createParser()->parseDefinition(['mode' => 'partial', 'properties' => ['a' => ['type' => 'object', 'properties' => [
            'v' => ['type' => 'vector', 'embedding' => ['provider' => 'test', 'source' => 'a']],
        ]]]]);
    }

    public function testSourcesWhichDoNotCompileAreRejected(): void
    {
        try {
            $this->createParser(sourceCompileErrors: [0 => 'unexpected token'])->parseDefinition(['mode' => 'partial', 'properties' => [
                'v' => ['type' => 'vector', 'embedding' => ['provider' => 'test', 'source' => 'document.a +']],
            ]]);
            $this->fail('Exception expected.');
        } catch (Client400BadContentException $exception) {
            $this->assertStringContainsString('does not compile: unexpected token', (string) $exception->getDetail());
        }
    }
}
