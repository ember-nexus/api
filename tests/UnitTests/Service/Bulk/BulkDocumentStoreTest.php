<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Bulk;

use App\Service\Bulk\BulkDocumentStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Syndesi\ElasticDataStructures\Type\Document;
use Syndesi\ElasticEntityManager\Type\EntityManager as ElasticEntityManager;

#[Small]
#[CoversClass(BulkDocumentStore::class)]
class BulkDocumentStoreTest extends TestCase
{
    use BulkTestTrait;

    public function testAnUnreachableSearchReportsEveryElementInsteadOfThrowing(): void
    {
        $entityManager = $this->createStub(ElasticEntityManager::class);
        $entityManager->method('getClient')->willThrowException(new RuntimeException('search is gone'));
        $documents = array_map(static fn (string $id): Document => (new Document())->setIdentifier($id)->setIndex('index'), ['a', 'b']);
        $store = $this->build(BulkDocumentStore::class, [ElasticEntityManager::class => $entityManager]);

        $this->assertSame(['a' => true, 'b' => true], $store->createSearchDocuments($documents));
        $this->assertSame(['a' => true, 'b' => true], $store->mergeSearchDocuments($documents));
        $this->assertSame(['a' => true, 'b' => true], $store->deleteSearchDocuments($documents));
    }

    public function testBigDocumentsAreSentInSeveralRequests(): void
    {
        $requests = 0;
        $entityManager = $this->createStub(ElasticEntityManager::class);
        $entityManager->method('getClient')->willReturnCallback(static function () use (&$requests): never {
            ++$requests;
            throw new RuntimeException('only counting');
        });
        $documents = array_map(static fn (string $id): Document => (new Document())->setIdentifier($id)->setIndex('index')->addProperty('text', str_repeat('a', 5_000_000)), ['a', 'b', 'c']);

        $failed = $this->build(BulkDocumentStore::class, [ElasticEntityManager::class => $entityManager])->createSearchDocuments($documents);

        $this->assertSame(['a' => true, 'b' => true, 'c' => true], $failed);
        $this->assertSame(2, $requests);
    }
}
