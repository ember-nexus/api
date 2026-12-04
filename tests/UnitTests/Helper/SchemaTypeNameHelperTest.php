<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Helper;

use App\Helper\SchemaTypeNameHelper;
use App\Type\ElementKind;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(SchemaTypeNameHelper::class)]
class SchemaTypeNameHelperTest extends TestCase
{
    /**
     * @return iterable<string, array{string, ElementKind|null}>
     */
    public static function names(): iterable
    {
        yield 'single word label' => ['User', ElementKind::NODE];
        yield 'camel case label' => ['SavedSearch', ElementKind::NODE];
        yield 'label with digits' => ['Item2Go', ElementKind::NODE];
        yield 'label with consecutive capitals' => ['HTTPLog', ElementKind::NODE];
        yield 'single word relation' => ['OWNS', ElementKind::RELATION];
        yield 'snake case relation' => ['HAS_READ_ACCESS', ElementKind::RELATION];
        yield 'relation with digits' => ['HAS_2_PARTS', ElementKind::RELATION];
        yield 'single letter is a relation' => ['A', ElementKind::RELATION];
        yield 'lowercase' => ['user', null];
        yield 'lower camel case' => ['savedSearch', null];
        yield 'snake case label' => ['Saved_Search', null];
        yield 'relation with trailing underscore' => ['HAS_', null];
        yield 'relation with double underscore' => ['HAS__ACCESS', null];
        yield 'relation starting with underscore' => ['_HAS', null];
        yield 'starting with digit' => ['1User', null];
        yield 'dash' => ['Saved-Search', null];
        yield 'empty' => ['', null];
        yield 'label with new line at the end' => ["User\n", null];
        yield 'too long label' => [str_repeat('a', 129), null];
    }

    #[DataProvider('names')]
    public function testKindIsDerivedFromTheName(string $name, ?ElementKind $expectedKind): void
    {
        $this->assertSame($expectedKind, SchemaTypeNameHelper::getKindFromName($name));
        $this->assertSame(ElementKind::NODE === $expectedKind, SchemaTypeNameHelper::isValidNodeLabel($name));
        $this->assertSame(ElementKind::RELATION === $expectedKind, SchemaTypeNameHelper::isValidRelationType($name));
        $this->assertSame(ElementKind::NODE === $expectedKind, SchemaTypeNameHelper::isValid(ElementKind::NODE, $name));
        $this->assertSame(ElementKind::RELATION === $expectedKind, SchemaTypeNameHelper::isValid(ElementKind::RELATION, $name));
    }

    public function testTooLongRelationTypeIsInvalid(): void
    {
        $this->assertTrue(SchemaTypeNameHelper::isValidRelationType(str_repeat('A', 128)));
        $this->assertFalse(SchemaTypeNameHelper::isValidRelationType(str_repeat('A', 129)));
    }

    public function testLabelAndRelationRulesNeverOverlap(): void
    {
        foreach (self::names() as [$name]) {
            $this->assertFalse(SchemaTypeNameHelper::isValidNodeLabel($name) && SchemaTypeNameHelper::isValidRelationType($name), $name);
        }
    }

    public function testDuplicatesWhichDifferOnlyInTheirCaseAreFound(): void
    {
        $this->assertSame('MyType', SchemaTypeNameHelper::findCaseInsensitiveDuplicate('Mytype', ['Other', 'MyType']));
        $this->assertNull(SchemaTypeNameHelper::findCaseInsensitiveDuplicate('MyType', ['MyType', 'Other']), 'the same name is no duplicate');
        $this->assertSame([['MyType', 'Mytype'], ['HAS_A', 'Has_A']], SchemaTypeNameHelper::findCaseInsensitiveDuplicates(['MyType', 'HAS_A', 'Mytype', 'Other', 'Has_A']));
        $this->assertSame([], SchemaTypeNameHelper::findCaseInsensitiveDuplicates(['MyType', 'MyType', 'Other']));
    }
}
