<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Index;

use App\Service\Index\IndexNameService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(IndexNameService::class)]
class IndexNameServiceTest extends TestCase
{
    public function testNodeAndRelationNames(): void
    {
        $service = new IndexNameService();

        $this->assertSame('eni_data_'.substr(hash('xxh3', '["neo4j-id","node","Data"]'), 0, 8), $service->getNodeIndexName('Data'));
        $this->assertSame('eni_has_read_access_'.substr(hash('xxh3', '["neo4j-id","relation","HAS_READ_ACCESS"]'), 0, 8), $service->getRelationIndexName('HAS_READ_ACCESS'));
    }

    public function testNodeAndRelationTypesWithTheSameNameGetDifferentNames(): void
    {
        $service = new IndexNameService();

        $this->assertNotSame($service->getNodeIndexName('Data'), $service->getRelationIndexName('Data'));
    }

    public function testNamesAreUniqueForTypesDifferingOnlyInCase(): void
    {
        $service = new IndexNameService();

        $this->assertNotSame($service->getNodeIndexName('Data'), $service->getNodeIndexName('DATA'));
    }

    public function testSlugIsLimitedAndSanitized(): void
    {
        $name = (new IndexNameService())->getNodeIndexName(str_repeat('a b', 40).'`;');

        $this->assertMatchesRegularExpression('/^eni_[a-z0-9_]{32}_[0-9a-f]{8}$/', $name);
    }

    public function testIsManagedIndexName(): void
    {
        $service = new IndexNameService();

        $this->assertTrue($service->isManagedIndexName('eni_x_00000000'));
        $this->assertTrue($service->isManagedIndexName('ember_nexus_node_id_x_00000000'), 'names of earlier versions');
        $this->assertTrue($service->isLegacyIndexName('ember_nexus_node_id_x_00000000'));
        $this->assertFalse($service->isLegacyIndexName('eni_x_00000000'));
        $this->assertFalse($service->isManagedIndexName('some_other_index'));
        $this->assertFalse($service->isManagedIndexName('ens_data_name_exact_00000000'), 'schema indices are managed by the migrations');
    }
}
