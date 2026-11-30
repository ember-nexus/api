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
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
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
            'title' => ['type' => 'string', 'required' => true, 'nullable' => false],
            'pages' => ['type' => 'integer', 'required' => false, 'nullable' => false],
            'price' => ['type' => 'number'],
            'available' => ['type' => 'boolean'],
            'published' => ['type' => 'datetime'],
            'tags' => ['type' => 'list', 'items' => ['type' => 'keyword', 'nullable' => false]],
            'notes' => ['type' => 'list', 'items' => ['type' => 'string', 'nullable' => true]],
            'author' => ['type' => 'object', 'properties' => [
                'name' => ['type' => 'string', 'required' => true],
                'age' => ['type' => 'integer'],
            ]],
        ];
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
            'author' => ['name' => 'x', 'age' => 3, 'unknown' => 1],
        ], null);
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
}
