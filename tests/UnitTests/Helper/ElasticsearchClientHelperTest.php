<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Helper;

use App\Helper\ElasticsearchClientHelper;
use Elastic\Elasticsearch\ClientBuilder;
use Elastic\Elasticsearch\ClientInterface;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;

#[Small]
#[CoversClass(ElasticsearchClientHelper::class)]
class ElasticsearchClientHelperTest extends TestCase
{
    use ProphecyTrait;

    public function testRealClientIsReturnedUnchanged(): void
    {
        $client = ClientBuilder::create()->setHosts(['http://localhost:9200'])->build();

        $this->assertSame($client, ElasticsearchClientHelper::requireClient($client));
    }

    public function testClientWhichIsOnlyTheInterfaceIsRejected(): void
    {
        $client = $this->prophesize(ClientInterface::class)->reveal();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage("Expected the Elasticsearch client to be an instance of 'Elastic\\Elasticsearch\\Client'");

        ElasticsearchClientHelper::requireClient($client);
    }
}
