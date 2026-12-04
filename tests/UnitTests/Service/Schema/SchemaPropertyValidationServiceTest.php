<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Schema;

use App\Exception\Client400BadContentException;
use App\Exception\Client400ForbiddenPropertyException;
use App\Exception\Client400MissingPropertyException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client400ForbiddenPropertyExceptionFactory;
use App\Factory\Exception\Client400MissingPropertyExceptionFactory;
use App\Service\Schema\SchemaPropertyValidationService;
use App\Type\ElementKind;
use App\Type\Schema\SchemaDefinition;
use App\Type\Schema\SchemaMode;
use App\Type\Schema\StorageLayout;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use stdClass;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[Small]
#[CoversClass(SchemaPropertyValidationService::class)]
class SchemaPropertyValidationServiceTest extends TestCase
{
    use ProphecyTrait;

    private function createService(): SchemaPropertyValidationService
    {
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())->willReturn('http://example.com/error');
        $generator = $urlGenerator->reveal();

        return new SchemaPropertyValidationService(
            new Client400BadContentExceptionFactory($generator),
            new Client400ForbiddenPropertyExceptionFactory($generator),
            new Client400MissingPropertyExceptionFactory($generator)
        );
    }

    /**
     * @param array<string, array<string, mixed>> $properties
     */
    private function schema(SchemaMode $mode, array $properties): SchemaDefinition
    {
        return new SchemaDefinition(ElementKind::NODE, 'Book', $mode, $properties);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function definitions(): array
    {
        return [
            'title' => ['type' => 'string', 'required' => true],
            'pages' => ['type' => 'integer', 'required' => false],
            'price' => ['type' => 'number'],
            'available' => ['type' => 'boolean'],
            'published' => ['type' => 'datetime'],
            'tags' => ['type' => 'list', 'items' => ['type' => 'string', 'nullable' => false]],
            'notes' => ['type' => 'list', 'items' => ['type' => 'string', 'nullable' => true]],
            'author' => ['type' => 'object', 'properties' => [
                'name' => ['type' => 'string', 'required' => true],
                'age' => ['type' => 'integer'],
            ]],
        ];
    }

    public function testStringsWhichTheSchemaPlacesInTheGraphAreLimitedInLength(): void
    {
        $properties = ['short' => ['type' => 'string', 'storage' => 'graph'], 'free' => ['type' => 'string']];
        $schema = $this->schema(SchemaMode::PARTIAL, $properties);
        $layout = new StorageLayout($properties);
        $service = $this->createService();

        $service->validate($schema, ['short' => str_repeat('ä', 1024), 'free' => str_repeat('a', 5000)], null, $layout);
        try {
            $service->validate($schema, ['short' => str_repeat('a', 1025)], null, $layout);
            $this->fail('Expected a bad content exception.');
        } catch (Client400BadContentException $exception) {
            $this->assertStringContainsString('at most 1024 characters', $exception->getDetail());
        }
    }

    public function testAutoSchemasValidateNothing(): void
    {
        $this->expectNotToPerformAssertions();
        $this->createService()->validate($this->schema(SchemaMode::AUTO, []), ['anything' => [1, 2]], null);
    }

    public function testValidDocumentPasses(): void
    {
        $this->expectNotToPerformAssertions();
        $this->createService()->validate($this->schema(SchemaMode::STRICT, self::definitions()), [
            'title' => 'T',
            'pages' => 3,
            'price' => 1,
            'available' => true,
            'published' => new DateTimeImmutable(),
            'tags' => ['a'],
            'notes' => ['a', null],
            'author' => ['name' => 'x', 'age' => 3],
        ], null);
    }

    public function testStrictSchemasRejectUnknownNestedProperties(): void
    {
        $this->expectException(Client400ForbiddenPropertyException::class);
        $this->createService()->validate($this->schema(SchemaMode::STRICT, self::definitions()), ['title' => 'T', 'author' => ['name' => 'x', 'unknown' => 1]], null);
    }

    public function testPartialSchemasAcceptUnknownNestedProperties(): void
    {
        $this->createService()->validate($this->schema(SchemaMode::PARTIAL, self::definitions()), ['title' => 'T', 'author' => ['name' => 'x', 'unknown' => 1]], null);

        $this->addToAssertionCount(1);
    }

    public function testStrictSchemasAcceptUnknownNestedPropertiesWhichAreAllowedExplicitly(): void
    {
        $schema = $this->schema(SchemaMode::STRICT, ['meta' => ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']], 'additionalProperties' => true]]);

        $this->createService()->validate($schema, ['meta' => ['a' => 1, 'free' => ['any' => 'thing']]], null);

        $this->addToAssertionCount(1);
    }

    public function testStrictSchemasCloseObjectsWithoutDefinedProperties(): void
    {
        $schema = $this->schema(SchemaMode::STRICT, ['meta' => ['type' => 'object']]);
        $service = $this->createService();

        $service->validate($schema, ['meta' => []], null);
        $service->validate($schema, ['meta' => ['removed' => null]], null);
        $this->expectException(Client400ForbiddenPropertyException::class);
        $service->validate($schema, ['meta' => ['x' => 1]], null);
    }

    public function testStrictSchemasCloseDeeplyNestedObjects(): void
    {
        $schema = $this->schema(SchemaMode::STRICT, ['outer' => ['type' => 'object', 'additionalProperties' => true, 'properties' => [
            'inner' => ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']]],
        ]]]);
        $service = $this->createService();

        $service->validate($schema, ['outer' => ['free' => 1, 'inner' => ['a' => 1]]], null);
        $this->expectException(Client400ForbiddenPropertyException::class);
        $service->validate($schema, ['outer' => ['inner' => ['a' => 1, 'b' => 2]]], null);
    }

    public function testStrictSchemasCloseObjectsInLists(): void
    {
        $schema = $this->schema(SchemaMode::STRICT, ['authors' => ['type' => 'list', 'items' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]]]]);
        $service = $this->createService();

        $service->validate($schema, ['authors' => [['name' => 'a']]], null);
        $this->expectException(Client400ForbiddenPropertyException::class);
        $service->validate($schema, ['authors' => [['name' => 'a', 'age' => 3]]], null);
    }

    public function testStrictSchemasKeepTypedAdditionalProperties(): void
    {
        $schema = $this->schema(SchemaMode::STRICT, ['labels' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']]]);
        $service = $this->createService();

        $service->validate($schema, ['labels' => ['a' => 'x']], null);
        $this->expectException(Client400BadContentException::class);
        $service->validate($schema, ['labels' => ['a' => 5]], null);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidValues(): iterable
    {
        yield 'string for integer' => [['pages' => '3']];
        yield 'float for integer' => [['pages' => 3.5]];
        yield 'string for number' => [['price' => '1']];
        yield 'int for boolean' => [['available' => 1]];
        yield 'string for datetime' => [['published' => '2026-01-01']];
        yield 'int for string' => [['title' => 3]];
        yield 'object for list' => [['tags' => ['a' => 'b']]];
        yield 'list for object' => [['author' => ['a']]];
        yield 'wrong item' => [['tags' => ['a', 3]]];
        yield 'null item not nullable' => [['tags' => ['a', null]]];
        yield 'wrong nested' => [['author' => ['name' => 'x', 'age' => 'old']]];
    }

    /**
     * @param array<string, mixed> $changed
     */
    #[DataProvider('invalidValues')]
    public function testInvalidValuesAreRejected(array $changed): void
    {
        $this->expectException(Client400BadContentException::class);
        $this->createService()->validate($this->schema(SchemaMode::PARTIAL, self::definitions()), ['title' => 'T', ...$changed], null);
    }

    /**
     * @return array<string, mixed>
     */
    private static function nestedDateTimeDefinitions(): array
    {
        return [
            'meta' => ['type' => 'object', 'properties' => ['at' => ['type' => 'datetime']], 'additionalProperties' => ['type' => 'datetime']],
            'dates' => ['type' => 'list', 'items' => ['type' => 'datetime', 'nullable' => false]],
        ];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function validNestedDateTimes(): iterable
    {
        yield 'offset' => ['2026-01-31T12:00:00+01:00'];
        yield 'utc offset' => ['2026-01-31T12:00:00+00:00'];
        yield 'Z' => ['2026-01-31T12:00:00Z'];
    }

    #[DataProvider('validNestedDateTimes')]
    public function testNestedDateTimesAreValid(string $value): void
    {
        $this->expectNotToPerformAssertions();
        $this->createService()->validate($this->schema(SchemaMode::PARTIAL, self::nestedDateTimeDefinitions()), [
            'meta' => ['at' => $value, 'other' => $value],
            'dates' => [$value, $value],
        ], null);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidNestedDateTimes(): iterable
    {
        yield 'date only in object' => [['meta' => ['at' => '2026-01-31']]];
        yield 'date only in additional properties' => [['meta' => ['other' => '2026-01-31']]];
        yield 'date only in list' => [['dates' => ['2026-01-31']]];
        yield 'no offset' => [['dates' => ['2026-01-31T12:00:00']]];
        yield 'offset without colon' => [['dates' => ['2026-01-31T12:00:00+0100']]];
        yield 'fractions' => [['dates' => ['2026-01-31T12:00:00.5Z']]];
        yield 'impossible date' => [['dates' => ['2026-02-31T12:00:00Z']]];
        yield 'integer' => [['meta' => ['at' => 5]]];
        yield 'datetime object' => [['dates' => [new DateTimeImmutable()]]];
    }

    /**
     * @param array<string, mixed> $changed
     */
    #[DataProvider('invalidNestedDateTimes')]
    public function testInvalidNestedDateTimesAreRejected(array $changed): void
    {
        try {
            $this->createService()->validate($this->schema(SchemaMode::PARTIAL, self::nestedDateTimeDefinitions()), $changed, null);
            $this->fail('Expected the datetime to be rejected.');
        } catch (Client400BadContentException $exception) {
            $this->assertStringContainsString('RFC 3339', $exception->getDetail());
        }
    }

    public function testMissingNestedRequiredPropertyIsRejected(): void
    {
        $this->expectException(Client400MissingPropertyException::class);
        $this->createService()->validate($this->schema(SchemaMode::PARTIAL, self::definitions()), ['title' => 'T', 'author' => ['age' => 3]], null);
    }

    public function testRequiredPropertyHasToBePresentOnCreate(): void
    {
        $this->expectException(Client400MissingPropertyException::class);
        $this->createService()->validate($this->schema(SchemaMode::PARTIAL, self::definitions()), ['pages' => 1], null);
    }

    public function testRequiredPropertyOfExistingElementCountsOnUpdate(): void
    {
        $this->expectNotToPerformAssertions();
        $this->createService()->validate($this->schema(SchemaMode::PARTIAL, self::definitions()), ['pages' => 1], ['title' => 'T']);
    }

    public function testRequiredPropertyCanNotBeRemoved(): void
    {
        $this->expectException(Client400MissingPropertyException::class);
        $this->createService()->validate($this->schema(SchemaMode::PARTIAL, self::definitions()), ['title' => null], ['title' => 'T']);
    }

    public function testNullRemovesOptionalProperties(): void
    {
        $this->expectNotToPerformAssertions();
        $this->createService()->validate($this->schema(SchemaMode::STRICT, self::definitions()), ['title' => 'T', 'pages' => null, 'undefined' => null], null);
    }

    public function testPartialSchemasAllowUndefinedProperties(): void
    {
        $this->expectNotToPerformAssertions();
        $this->createService()->validate($this->schema(SchemaMode::PARTIAL, self::definitions()), ['title' => 'T', 'free' => ['a' => 1]], null);
    }

    public function testStrictSchemasRejectUndefinedProperties(): void
    {
        $this->expectException(Client400ForbiddenPropertyException::class);
        $this->createService()->validate($this->schema(SchemaMode::STRICT, self::definitions()), ['title' => 'T', 'free' => 1], null);
    }

    public function testEmptyArrayIsAValidObjectAndList(): void
    {
        $this->expectNotToPerformAssertions();
        $this->createService()->validate($this->schema(SchemaMode::PARTIAL, [
            'o' => ['type' => 'object'],
            'l' => ['type' => 'list'],
        ]), ['o' => [], 'l' => []], null);
    }

    /**
     * @return array<string, array{array<string, mixed>, mixed, bool}>
     */
    public static function vectorProvider(): array
    {
        $float = ['type' => 'vector', 'dimensions' => 3, 'elementType' => 'float'];
        $byte = ['type' => 'vector', 'dimensions' => 2, 'elementType' => 'byte'];
        $bit = ['type' => 'vector', 'dimensions' => 16, 'elementType' => 'bit'];

        return [
            'float ok' => [$float, [0.1, 2, -3.5], true],
            'float too short' => [$float, [0.1, 2], false],
            'float too long' => [$float, [1, 2, 3, 4], false],
            'float with string' => [$float, [1, 2, '3'], false],
            'float with null' => [$float, [1, 2, null], false],
            'float with nan' => [$float, [1, 2, NAN], false],
            'float no list' => [$float, ['a' => 1, 'b' => 2, 'c' => 3], false],
            'float no array' => [$float, 'abc', false],
            'byte ok' => [$byte, [-128, 127], true],
            'byte out of range' => [$byte, [1, 128], false],
            'byte with float' => [$byte, [1, 1.5], false],
            'bit ok, 16 bits are 2 bytes' => [$bit, [-1, 5], true],
            'bit wrong length' => [$bit, [1, 2, 3], false],
        ];
    }

    /**
     * @param array<string, mixed> $definition
     */
    #[DataProvider('vectorProvider')]
    public function testVectors(array $definition, mixed $value, bool $valid): void
    {
        if (!$valid) {
            $this->expectException(Client400BadContentException::class);
        }

        $this->createService()->validate($this->schema(SchemaMode::PARTIAL, ['v' => $definition]), ['v' => $value], null);

        $this->addToAssertionCount(1);
    }

    public function testAdditionalPropertiesOfObjectsCanBeForbidden(): void
    {
        $schema = $this->schema(SchemaMode::PARTIAL, ['meta' => ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']], 'additionalProperties' => false]]);
        $service = $this->createService();

        $service->validate($schema, ['meta' => ['a' => 1]], null);
        $service->validate($schema, ['meta' => ['a' => 1, 'b' => null]], null);
        $this->expectException(Client400ForbiddenPropertyException::class);
        $service->validate($schema, ['meta' => ['a' => 1, 'b' => 2]], null);
    }

    public function testAdditionalPropertiesCanHaveATypeAndAreOptional(): void
    {
        $schema = $this->schema(SchemaMode::PARTIAL, ['labels' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']]]);
        $service = $this->createService();

        $service->validate($schema, ['labels' => []], null);
        $service->validate($schema, ['labels' => ['a' => 'x', 'b' => 'y', 'c' => null]], null);
        $this->expectException(Client400BadContentException::class);
        $service->validate($schema, ['labels' => ['a' => 'x', 'b' => 5]], null);
    }

    public function testTypedAdditionalPropertiesDoNotChangeDefinedOnes(): void
    {
        $schema = $this->schema(SchemaMode::PARTIAL, ['m' => ['type' => 'object', 'properties' => ['n' => ['type' => 'string']], 'additionalProperties' => ['type' => 'integer']]]);
        $service = $this->createService();

        $service->validate($schema, ['m' => ['n' => 'text', 'count' => 3]], null);
        $this->expectException(Client400BadContentException::class);
        $service->validate($schema, ['m' => ['n' => 5]], null);
    }

    public function testObjectsWithoutDefinedPropertiesStillValidateAdditionalProperties(): void
    {
        $schema = $this->schema(SchemaMode::PARTIAL, ['m' => ['type' => 'object', 'additionalProperties' => false]]);

        $this->expectException(Client400ForbiddenPropertyException::class);
        $this->createService()->validate($schema, ['m' => ['x' => 1]], null);
    }

    public function testAdditionalPropertiesOfListItemsAreValidated(): void
    {
        $schema = $this->schema(SchemaMode::PARTIAL, ['l' => ['type' => 'list', 'items' => ['type' => 'object', 'additionalProperties' => ['type' => 'boolean']]]]);
        $service = $this->createService();

        $service->validate($schema, ['l' => [['a' => true], []]], null);
        $this->expectException(Client400BadContentException::class);
        $service->validate($schema, ['l' => [['a' => true], ['b' => 'x']]], null);
    }

    public function testElementIdsAreValidatedByFormat(): void
    {
        $schema = $this->schema(SchemaMode::PARTIAL, ['ref' => ['type' => 'elementId'], 'refs' => ['type' => 'list', 'items' => ['type' => 'elementId']]]);
        $service = $this->createService();
        $id = '02IiNr0GOoKiPMLSxpKrArvUWmaEqZ5h7Uybr';

        $service->validate($schema, ['ref' => $id, 'refs' => [$id, $id]], null);
        $service->validate($schema, ['ref' => null], null);
        $this->expectException(Client400BadContentException::class);
        $service->validate($schema, ['ref' => 'not-an-id'], null);
    }

    public function testElementIdsOfListsAreValidated(): void
    {
        $schema = $this->schema(SchemaMode::PARTIAL, ['refs' => ['type' => 'list', 'items' => ['type' => 'elementId']]]);

        $this->expectException(Client400BadContentException::class);
        $this->createService()->validate($schema, ['refs' => ['02IiNr0GOoKiPMLSxpKrArvUWmaEqZ5h7Uybr', 5]], null);
    }

    public function testElementIdsMustBeStrings(): void
    {
        $schema = $this->schema(SchemaMode::PARTIAL, ['ref' => ['type' => 'elementId']]);

        $this->expectException(Client400BadContentException::class);
        $this->createService()->validate($schema, ['ref' => 12], null);
    }

    public function testGeoValuesAreValidated(): void
    {
        $schema = $this->schema(SchemaMode::PARTIAL, [
            'where' => ['type' => 'point'],
            'high' => ['type' => 'point', 'dimensions' => 3],
            'route' => ['type' => 'linestring'],
            'area' => ['type' => 'polygon'],
            'stops' => ['type' => 'list', 'items' => ['type' => 'point']],
        ]);
        $service = $this->createService();

        $service->validate($schema, [
            'where' => ['type' => 'Point', 'coordinates' => [13.4, 52.5]],
            'high' => ['type' => 'Point', 'coordinates' => [13.4, 52.5, 30]],
            'route' => ['type' => 'LineString', 'coordinates' => [[0, 0], [1, 1]]],
            'area' => ['type' => 'Polygon', 'coordinates' => [[[0, 0], [10, 0], [10, 10], [0, 0]]]],
            'stops' => [['type' => 'Point', 'coordinates' => [1, 2]]],
        ], null);
        $service->validate($schema, ['where' => null], null);
        $this->addToAssertionCount(1);
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('invalidGeoProvider')]
    public function testInvalidGeoValuesAreRejected(array $data): void
    {
        $schema = $this->schema(SchemaMode::PARTIAL, [
            'where' => ['type' => 'point'],
            'high' => ['type' => 'point', 'dimensions' => 3],
            'route' => ['type' => 'linestring'],
            'area' => ['type' => 'polygon'],
        ]);

        $this->expectException(Client400BadContentException::class);
        $this->createService()->validate($schema, $data, null);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidGeoProvider(): iterable
    {
        yield 'point as string' => [['where' => 'POINT (1 2)']];
        yield 'point with 3 numbers' => [['where' => ['type' => 'Point', 'coordinates' => [1, 2, 3]]]];
        yield 'point with 2 numbers' => [['high' => ['type' => 'Point', 'coordinates' => [1, 2]]]];
        yield 'line as point' => [['where' => ['type' => 'LineString', 'coordinates' => [[0, 0], [1, 1]]]]];
        yield 'short line' => [['route' => ['type' => 'LineString', 'coordinates' => [[0, 0]]]]];
        yield 'open polygon' => [['area' => ['type' => 'Polygon', 'coordinates' => [[[0, 0], [1, 0], [1, 1], [0, 1]]]]]];
    }

    public function testEnumOnlyAcceptsItsValues(): void
    {
        $service = $this->createService();
        $schema = $this->schema(SchemaMode::PARTIAL, [
            'status' => ['type' => 'string', 'required' => false, 'enum' => ['draft', 'published']],
            'tags' => ['type' => 'list', 'items' => ['type' => 'string', 'nullable' => false, 'enum' => ['a', 'b']]],
        ]);

        $service->validate($schema, ['status' => 'draft', 'tags' => ['a', 'b', 'a']], null);
        $service->validate($schema, ['status' => null], null);
        foreach ([['status' => 'Draft'], ['status' => 'archived'], ['tags' => ['a', 'c']]] as $properties) {
            try {
                $service->validate($schema, $properties, null);
                $this->fail('a value outside of the enum was accepted');
            } catch (Client400BadContentException $exception) {
                $this->assertStringContainsString('one of', $exception->getDetail());
            }
        }
    }

    public function testMaxLengthCountsCharactersNotBytes(): void
    {
        $service = $this->createService();
        $schema = $this->schema(SchemaMode::PARTIAL, ['code' => ['type' => 'string', 'required' => false, 'maxLength' => 3]]);

        $service->validate($schema, ['code' => 'äöü'], null);
        $service->validate($schema, ['code' => 'abc'], null);
        $this->expectException(Client400BadContentException::class);
        $service->validate($schema, ['code' => 'abcd'], null);
    }

    public function testEmptyObjectsAreValidWhereObjectsAreAndNowhereElse(): void
    {
        $service = $this->createService();
        $schema = $this->schema(SchemaMode::STRICT, [
            'meta' => ['type' => 'object'],
            'author' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']], 'additionalProperties' => ['type' => 'object']],
            'tags' => ['type' => 'list'],
            'embedding' => ['type' => 'vector', 'dimensions' => 2],
        ]);

        $service->validate($schema, ['meta' => new stdClass(), 'author' => new stdClass()], null);
        $service->validate($schema, ['author' => ['name' => 'N', 'extra' => new stdClass()]], null);
        $this->addToAssertionCount(1);

        foreach (['tags', 'embedding'] as $property) {
            try {
                $service->validate($schema, [$property => new stdClass()], null);
                $this->fail('An empty object is no '.$property);
            } catch (Client400BadContentException) {
                $this->addToAssertionCount(1);
            }
        }
        try {
            $service->validate($schema, ['author' => ['name' => new stdClass()]], null);
            $this->fail('An empty object is no string');
        } catch (Client400BadContentException) {
            $this->addToAssertionCount(1);
        }
    }
}
