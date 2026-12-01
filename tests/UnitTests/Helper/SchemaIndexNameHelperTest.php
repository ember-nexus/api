<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Helper;

use App\Helper\SchemaIndexNameHelper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(SchemaIndexNameHelper::class)]
class SchemaIndexNameHelperTest extends TestCase
{
    public function testNameIsReadable(): void
    {
        $this->assertMatchesRegularExpression('/^ens_place_address_city_exact_[0-9a-f]{8}$/', SchemaIndexNameHelper::build('neo4j-property', 'Place', 'address.city', 'exact'));
    }

    public function testNameWithoutPropertyHasNoPropertySegment(): void
    {
        $this->assertMatchesRegularExpression('/^ens_place_fulltext_[0-9a-f]{8}$/', SchemaIndexNameHelper::build('mongodb-text', 'Place', '', 'fulltext'));
    }

    public function testNameIsStable(): void
    {
        $this->assertSame(
            SchemaIndexNameHelper::build('neo4j-property', 'Place', 'name', 'exact'),
            SchemaIndexNameHelper::build('neo4j-property', 'Place', 'name', 'exact')
        );
    }

    public function testSlugLowercasesAndReplacesInvalidCharacters(): void
    {
        $this->assertSame('has_tag_1', SchemaIndexNameHelper::slug('HAS-Tag.1'));
        $this->assertSame('____', SchemaIndexNameHelper::slug('äö'), 'every byte outside of the allowed characters becomes an underscore, ä and ö have two each');
    }

    public function testSlugIsTruncated(): void
    {
        $slug = SchemaIndexNameHelper::slug(str_repeat('a', 100));

        $this->assertSame(SchemaIndexNameHelper::MAX_SLUG_LENGTH, strlen($slug));
        $this->assertSame(str_repeat('a', SchemaIndexNameHelper::MAX_SLUG_LENGTH), $slug);
    }

    public function testLongNamesKeepABoundedLength(): void
    {
        $name = SchemaIndexNameHelper::build('neo4j-property', str_repeat('T', 200), str_repeat('p', 200), 'exact');

        // prefix, two slugs, intent, hash and their separators
        $this->assertSame(strlen('ens_') + 2 * SchemaIndexNameHelper::MAX_SLUG_LENGTH + strlen('_exact_') + 1 + 8, strlen($name));
    }

    public function testNamesWithTheSameSlugDoNotCollide(): void
    {
        $this->assertNotSame(
            SchemaIndexNameHelper::build('neo4j-property', 'Place', 'a-b', 'exact'),
            SchemaIndexNameHelper::build('neo4j-property', 'Place', 'a_b', 'exact')
        );
        $this->assertNotSame(
            SchemaIndexNameHelper::build('neo4j-property', 'Place', str_repeat('a', 40).'1', 'exact'),
            SchemaIndexNameHelper::build('neo4j-property', 'Place', str_repeat('a', 40).'2', 'exact'),
            'names which differ only after the truncation'
        );
        $this->assertNotSame(
            SchemaIndexNameHelper::build('neo4j-property', 'place', 'name', 'exact'),
            SchemaIndexNameHelper::build('neo4j-property', 'Place', 'name', 'exact'),
            'type names are case sensitive'
        );
    }

    public function testKindIsPartOfTheHash(): void
    {
        $this->assertNotSame(
            SchemaIndexNameHelper::build('neo4j-property', 'Place', 'name', 'exact'),
            SchemaIndexNameHelper::build('neo4j-raw', 'Place', 'name', 'exact')
        );
    }

    public function testChangedOptionsRenameTheIndex(): void
    {
        $this->assertNotSame(
            SchemaIndexNameHelper::build('neo4j-raw', 'Place', 'name', 'raw', ['indexProvider' => 'text-1.0']),
            SchemaIndexNameHelper::build('neo4j-raw', 'Place', 'name', 'raw', ['indexProvider' => 'text-2.0'])
        );
    }

    public function testEmptyOptionsAreLikeNoOptions(): void
    {
        $this->assertSame(
            SchemaIndexNameHelper::build('neo4j-raw', 'Place', 'name', 'raw'),
            SchemaIndexNameHelper::build('neo4j-raw', 'Place', 'name', 'raw', [])
        );
    }

    public function testOrderOfOptionKeysDoesNotMatter(): void
    {
        $this->assertSame(
            SchemaIndexNameHelper::build('neo4j-raw', 'Place', 'name', 'raw', ['indexConfig' => ['b' => 2, 'a' => 1], 'indexProvider' => 'x']),
            SchemaIndexNameHelper::build('neo4j-raw', 'Place', 'name', 'raw', ['indexProvider' => 'x', 'indexConfig' => ['a' => 1, 'b' => 2]])
        );
    }

    public function testOrderOfListItemsMatters(): void
    {
        $this->assertNotSame(
            SchemaIndexNameHelper::build('neo4j-raw', 'Place', 'name', 'raw', ['fields' => ['a', 'b']]),
            SchemaIndexNameHelper::build('neo4j-raw', 'Place', 'name', 'raw', ['fields' => ['b', 'a']])
        );
    }
}
