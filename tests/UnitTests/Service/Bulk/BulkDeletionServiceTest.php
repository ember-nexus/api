<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Bulk;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\EventSystem\EntityManager\Event\ElementPostDeleteEvent;
use App\Factory\Exception\Client423LockedExceptionFactory;
use App\Service\Bulk\BulkAccessPrimingService;
use App\Service\Bulk\BulkChunkWriter;
use App\Service\Bulk\BulkDeletionService;
use App\Service\Bulk\BulkDocumentStore;
use App\Service\Bulk\BulkProblemService;
use App\Service\DescendantDeletionService;
use App\Service\ElementFileDeletionService;
use App\Service\ElementManager;
use App\Service\ElementRequestLockService;
use App\Service\ElementTypeService;
use App\Service\Lock\ElementLockGuardService;
use App\Service\Lock\ElementLockService;
use App\Type\Bulk\BulkLine;
use App\Type\Bulk\BulkMethod;
use App\Type\Bulk\BulkRequest;
use App\Type\ElementKind;
use App\Type\NodeElement;
use App\Type\RelationElement;
use App\Type\ResolvedType;
use App\Type\Uuid;
use Laudis\Neo4j\Contracts\ClientInterface;
use Laudis\Neo4j\Databags\SummarizedResult;
use Laudis\Neo4j\Types\CypherMap;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use RuntimeException;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;

#[Small]
#[CoversClass(BulkDeletionService::class)]
class BulkDeletionServiceTest extends TestCase
{
    use BulkTestTrait;

    /**
     * @var array<string, NodeElement|RelationElement>
     */
    private array $elements = [];
    /**
     * @var array<string, string> child id by id of its parent
     */
    private array $children = [];
    /**
     * @var list<string> ids of the nodes to which the user has delete access without condition
     */
    private array $unconditional = [];
    private int $deletedFiles = 0;
    private int $deletedDocuments = 0;

    /**
     * @SuppressWarnings("PHPMD.UnusedFormalParameter")
     */
    public function testAnUnreachableQueueDoesNotStopTheCleanup(): void
    {
        $parent = $this->node();
        $this->children[$parent] = $this->node();
        $this->unconditional = [$parent];
        $other = $this->node();
        $lines = [$this->line(1, $parent), $this->line(2, $other)];
        $descendants = $this->createStub(DescendantDeletionService::class);
        $descendants->method('scheduleDeletion')->willReturnCallback(static function (Uuid $id, bool $deleted, array $childIds): void {
            if ([] !== $childIds) {
                throw new RuntimeException('queue is gone');
            }
        });

        $this->delete($lines, [DescendantDeletionService::class => $descendants]);

        $this->assertSame([500, 204], [$lines[0]->toResult()['status'], $lines[1]->toResult()['status']]);
        $this->assertSame([1, 1], [$this->deletedFiles, $this->deletedDocuments]);
    }

    public function testAnUnreachableQueueOfAnEventListenerDoesNotStopTheCleanup(): void
    {
        $first = $this->node();
        $second = $this->node();
        $lines = [$this->line(1, $first), $this->line(2, $second)];
        $dispatcher = $this->createStub(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnCallback(static function (object $event) use ($first): object {
            if ($event instanceof ElementPostDeleteEvent && $event->getElement()->getId()?->toString() === $first) {
                throw new RuntimeException('queue is gone');
            }

            return $event;
        });

        $this->delete($lines, [EventDispatcherInterface::class => $dispatcher]);

        $this->assertSame([500, 204], [$lines[0]->toResult()['status'], $lines[1]->toResult()['status']]);
        $this->assertSame([1, 1], [$this->deletedFiles, $this->deletedDocuments]);
    }

    public function testDeletingAParentNeedsUnconditionalAccess(): void
    {
        $parent = $this->node();
        $this->children[$parent] = $this->node();
        $line = $this->line(1, $parent);

        $this->delete([$line]);

        $this->assertSame(403, $line->toResult()['status']);
        $this->assertSame(0, $this->deletedDocuments);
    }

    public function testAnElementWhoseRequestLockExpiredIsNotDeleted(): void
    {
        $line = $this->line(1, $this->node());
        $locks = $this->createStub(ElementRequestLockService::class);
        $locks->method('acquireMany')->willReturnCallback(static fn (array $ids): array => [(string) $ids[0] => 'token']);
        $locks->method('refreshMany')->willReturn([]);

        $this->delete([$line], [ElementRequestLockService::class => $locks]);

        $this->assertSame(409, $line->toResult()['status']);
        $this->assertSame(0, $this->deletedDocuments);
    }

    public function testAnElementWhichAnotherRequestModifiesIsNotDeleted(): void
    {
        $line = $this->line(1, $this->node());
        $locks = $this->createStub(ElementRequestLockService::class);
        $locks->method('acquireMany')->willReturn([]);

        $this->delete([$line], [ElementRequestLockService::class => $locks]);

        $this->assertSame(409, $line->toResult()['status']);
    }

    public function testElementsWhichALockProtectsAreNotDeleted(): void
    {
        $locked = $this->node();
        $lines = [$this->line(1, $locked), $this->line(2, $this->node())];
        $lockService = $this->createStub(ElementLockService::class);
        $lockService->method('hasAnyLocks')->willReturn(true);
        $guard = $this->createStub(ElementLockGuardService::class);
        $guard->method('getRemovalRefusals')->willReturn([$locked => $this->build(Client423LockedExceptionFactory::class)->createFromLockedType('Data')]);

        $this->delete($lines, [ElementLockService::class => $lockService, ElementLockGuardService::class => $guard]);

        $this->assertSame([423, 204], [$lines[0]->toResult()['status'], $lines[1]->toResult()['status']]);
    }

    public function testElementsWhoseDocumentsCanNotBeDeletedAreReported(): void
    {
        $first = $this->node();
        $line = $this->line(1, $first);
        $store = $this->createStub(BulkDocumentStore::class);
        $store->method('delete')->willReturn([$first => true]);

        $this->delete([$line], [BulkDocumentStore::class => $store]);

        $this->assertSame(500, $line->toResult()['status']);
    }

    private function node(): string
    {
        $id = Uuid::generate();
        $this->elements[$id->toString()] = (new NodeElement())->setId($id)->setLabel('Data');

        return $id->toString();
    }

    private function line(int $number, string $id): BulkLine
    {
        $line = new BulkLine($number, 0, 0);
        $line->method = BulkMethod::DELETE;
        $line->id = Uuid::fromString($id);

        return $line;
    }

    /**
     * @param list<BulkLine>              $lines
     * @param array<class-string, object> $dependencies
     */
    private function delete(array $lines, array $dependencies = []): void
    {
        $client = $this->createStub(ClientInterface::class);
        $client->method('runStatement')->willReturnCallback(function (object $statement): SummarizedResult {
            $rows = [];
            if (str_contains($statement->getText(), 'child.id AS childId')) {
                foreach ($this->children as $id => $childId) {
                    $rows[] = new CypherMap(['id' => $id, 'childId' => $childId]);
                }
            }
            $summary = null;

            return new SummarizedResult($summary, $rows);
        });
        $entityManager = $this->createStub(CypherEntityManager::class);
        $entityManager->method('getClient')->willReturn($client);

        $priming = $this->createStub(BulkAccessPrimingService::class);
        $priming->method('primeNodes')->willReturnCallback(fn (): array => array_fill_keys($this->unconditional, true));
        $typeService = $this->createStub(ElementTypeService::class);
        $typeService->method('resolve')->willReturn(new ResolvedType(ElementKind::NODE, 'Data'));
        $elementManager = $this->createStub(ElementManager::class);
        $elementManager->method('getElements')->willReturnCallback(fn (array $ids): array => array_values(array_filter(array_map(
            fn (Uuid $id): NodeElementInterface|RelationElementInterface|null => $this->elements[$id->toString()] ?? null,
            $ids
        ))));
        $locks = $this->createStub(ElementRequestLockService::class);
        $locks->method('acquireMany')->willReturnCallback(static fn (array $ids): array => array_fill_keys(array_map(strval(...), $ids), 'token'));
        $locks->method('refreshMany')->willReturnArgument(0);
        $writer = $this->createStub(BulkChunkWriter::class);
        $writer->method('write')->willReturn(['written' => [], 'failures' => []]);
        $store = $this->createStub(BulkDocumentStore::class);
        $store->method('delete')->willReturnCallback(function (): array {
            ++$this->deletedDocuments;

            return [];
        });
        $files = $this->createStub(ElementFileDeletionService::class);
        $files->method('deleteFiles')->willReturnCallback(function (): void {
            ++$this->deletedFiles;
        });

        $this->build(BulkDeletionService::class, $dependencies + [
            CypherEntityManager::class => $entityManager,
            BulkAccessPrimingService::class => $priming,
            ElementTypeService::class => $typeService,
            ElementManager::class => $elementManager,
            ElementRequestLockService::class => $locks,
            BulkChunkWriter::class => $writer,
            BulkDocumentStore::class => $store,
            ElementFileDeletionService::class => $files,
            BulkProblemService::class => $this->buildProblemService(),
        ])->delete(new BulkRequest('', Uuid::generate(), null, false), $lines);
    }
}
