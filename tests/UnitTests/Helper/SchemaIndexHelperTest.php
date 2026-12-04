<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Helper;

use App\Helper\SchemaIndexHelper;
use App\Type\Schema\SchemaIndexIntent;
use App\Type\Schema\StorageBackend;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(SchemaIndexHelper::class)]
class SchemaIndexHelperTest extends TestCase
{
    /**
     * @param array<string, mixed>    $definition
     * @param list<SchemaIndexIntent> $expected
     */
    #[DataProvider('provider')]
    public function testResolve(array $definition, string $target, array $expected, ?StorageBackend $primary = StorageBackend::NEO4J): void
    {
        $this->assertSame($expected, SchemaIndexHelper::resolve($definition, $target, $primary));
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string, 2: list<SchemaIndexIntent>, 3?: StorageBackend|null}>
     */
    public static function provider(): iterable
    {
        yield 'no setting' => [['type' => 'string'], 'neo4j', []];
        yield 'intent applies to its databases' => [['index' => 'exact'], 'neo4j', [SchemaIndexIntent::EXACT]];
        yield 'intent does not apply to elasticsearch without naming it' => [['index' => 'exact'], 'elasticsearch', []];
        yield 'vector is for elasticsearch' => [['index' => 'vector'], 'elasticsearch', [SchemaIndexIntent::VECTOR]];
        yield 'vector is not for neo4j' => [['index' => 'vector'], 'neo4j', []];
        yield 'list' => [['index' => ['exact', 'fulltext']], 'neo4j', [SchemaIndexIntent::EXACT, SchemaIndexIntent::FULLTEXT]];
        yield 'duplicates are dropped' => [['index' => ['exact', 'exact']], 'neo4j', [SchemaIndexIntent::EXACT]];
        yield 'naming a database applies the intent to it' => [['index' => ['elasticsearch' => 'exact']], 'elasticsearch', [SchemaIndexIntent::EXACT]];
        yield 'database list' => [['index' => ['elasticsearch' => ['fulltext', 'exact']]], 'elasticsearch', [SchemaIndexIntent::FULLTEXT, SchemaIndexIntent::EXACT]];
        yield 'default applies to databases without entry' => [['index' => ['default' => 'exact', 'elasticsearch' => 'fulltext']], 'neo4j', [SchemaIndexIntent::EXACT]];
        yield 'entry beats default' => [['index' => ['default' => 'exact', 'neo4j' => false]], 'neo4j', []];
        yield 'default does not reach other databases for exact' => [['index' => ['default' => 'exact']], 'elasticsearch', []];
        yield 'unknown values are ignored' => [['index' => 'fast'], 'neo4j', []];
        yield 'intent applies to the database which stores the value' => [['index' => 'exact'], 'mongodb', [SchemaIndexIntent::EXACT], StorageBackend::MONGODB];
        yield 'intent does not apply to the database which does not store the value' => [['index' => 'exact'], 'neo4j', [], StorageBackend::MONGODB];
        yield 'geo of points in neo4j' => [['index' => 'geo'], 'neo4j', [SchemaIndexIntent::GEO]];
        yield 'geo of geometries in mongodb' => [['index' => 'geo'], 'mongodb', [SchemaIndexIntent::GEO], StorageBackend::MONGODB];
        yield 'without the storage only vectors have a default' => [['index' => ['exact', 'vector']], 'elasticsearch', [SchemaIndexIntent::VECTOR], null];
        yield 'named databases do not depend on the storage' => [['index' => ['neo4j' => 'exact']], 'neo4j', [SchemaIndexIntent::EXACT], null];
    }
}
