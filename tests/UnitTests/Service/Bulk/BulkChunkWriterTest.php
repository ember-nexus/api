<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Bulk;

use App\Service\Bulk\BulkChunkWriter;
use Laudis\Neo4j\Contracts\ClientInterface;
use Laudis\Neo4j\Databags\Neo4jError;
use Laudis\Neo4j\Databags\Statement;
use Laudis\Neo4j\Exception\Neo4jException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;
use Throwable;

#[Small]
#[CoversClass(BulkChunkWriter::class)]
class BulkChunkWriterTest extends TestCase
{
    use BulkTestTrait;

    public function testAChunkWithBadDataIsSplitUntilTheBadItemIsIsolated(): void
    {
        [$written, $failed, $attempts] = $this->write(new Neo4jException([Neo4jError::fromMessageAndCode('Neo.ClientError.Schema.ConstraintValidationFailed', 'bad')]));

        $this->assertSame(['a', 'b', 'd'], $written);
        $this->assertSame(['c'], $failed);
        $this->assertGreaterThan(1, $attempts);
    }

    public function testAChunkIsNotSplitIfTheDataIsNotTheProblem(): void
    {
        [$written, $failed, $attempts] = $this->write(new RuntimeException('connection lost'));

        $this->assertSame([], $written);
        $this->assertSame(['a', 'b', 'c', 'd'], $failed);
        $this->assertSame(1, $attempts);
    }

    /**
     * @return array{list<string>, list<mixed>, int}
     */
    private function write(Throwable $error): array
    {
        $attempts = 0;
        $batch = [];
        $client = $this->createStub(ClientInterface::class);
        $client->method('writeTransaction')->willReturnCallback(static function () use (&$attempts, &$batch, $error): array {
            ++$attempts;
            if (in_array('c', $batch, true)) {
                throw $error;
            }

            return array_combine($batch, $batch);
        });
        $entityManager = $this->createStub(CypherEntityManager::class);
        $entityManager->method('getClient')->willReturn($client);

        $result = $this->build(BulkChunkWriter::class, [CypherEntityManager::class => $entityManager])->write(
            ['a', 'b', 'c', 'd'],
            static function (array $items) use (&$batch): array {
                $batch = $items;

                return [Statement::create('RETURN 1')];
            }
        );

        return [array_keys($result['written']), array_column($result['failures'], 'item'), $attempts];
    }
}
