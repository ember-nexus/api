<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Bulk;

use App\Contract\NodeElementInterface;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Service\Bulk\BulkChunkWriter;
use App\Service\Bulk\BulkDocumentStore;
use App\Service\Bulk\BulkProblemService;
use App\Service\Bulk\BulkUpdateService;
use App\Service\ElementAccessGuardService;
use App\Service\ElementFragmentizeService;
use App\Service\ElementManager;
use App\Service\ElementRequestLockService;
use App\Service\ResetElementPropertiesService;
use App\Service\UpdateElementFromRawDataService;
use App\Type\Bulk\BulkLine;
use App\Type\Bulk\BulkMethod;
use App\Type\Bulk\BulkRequest;
use App\Type\FragmentGroup;
use App\Type\NodeElement;
use App\Type\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Syndesi\MongoDataStructures\Type\Document as MongoDocument;

#[Small]
#[CoversClass(BulkUpdateService::class)]
class BulkUpdateServiceTest extends TestCase
{
    use BulkTestTrait;

    /**
     * @var array<string, NodeElement>
     */
    private array $elements = [];
    /**
     * @var list<string> ids which the graph write finds
     */
    private array $writable = [];
    private int $resets = 0;

    public function testElementsAreWrittenAndOnlyPutResetsThem(): void
    {
        $lines = [$this->line(1, BulkMethod::PATCH), $this->line(2, BulkMethod::PUT)];

        $this->update($lines);

        $this->assertSame([204, 204], $this->getStatuses($lines));
        $this->assertSame(1, $this->resets);
    }

    /**
     * @SuppressWarnings("PHPMD.UnusedFormalParameter")
     */
    public function testElementsWithoutAccessAreNotWritten(): void
    {
        $lines = [$this->line(1), $this->line(2)];
        $hidden = (string) $lines[0]->id;
        $guard = $this->createStub(ElementAccessGuardService::class);
        $guard->method('assertHasAccessToElement')->willReturnCallback(function (Uuid $userId, Uuid $id) use ($hidden): void {
            if ($id->toString() === $hidden) {
                throw $this->build(Client404NotFoundExceptionFactory::class)->createFromTemplate();
            }
        });

        $this->update($lines, [ElementAccessGuardService::class => $guard]);

        $this->assertSame([404, 204], $this->getStatuses($lines));
    }

    public function testElementsWhichAnotherRequestModifiesAreNotWritten(): void
    {
        $lines = [$this->line(1), $this->line(2)];
        $held = (string) $lines[0]->id;
        $locks = $this->createStub(ElementRequestLockService::class);
        $locks->method('acquireMany')->willReturnCallback(static fn (array $ids): array => array_fill_keys(array_diff(array_map(strval(...), $ids), [$held]), 'token'));

        $this->update($lines, [ElementRequestLockService::class => $locks]);

        $this->assertSame([409, 204], $this->getStatuses($lines));
    }

    public function testElementsWhichAreGoneAreNotFound(): void
    {
        $lines = [$this->line(1), $this->line(2), $this->line(3)];
        // gone before the elements are loaded, and between that and the write
        unset($this->elements[(string) $lines[0]->id]);
        $this->writable = [(string) $lines[2]->id];

        $this->update($lines);

        $this->assertSame([404, 404, 204], $this->getStatuses($lines));
    }

    public function testElementsWhoseDocumentsCanNotBeWrittenAreReported(): void
    {
        $lines = [$this->line(1), $this->line(2)];
        $store = $this->createStub(BulkDocumentStore::class);
        $store->method('merge')->willReturn([(string) $lines[0]->id => true]);

        $this->update($lines, [BulkDocumentStore::class => $store]);

        $this->assertSame([500, 204], $this->getStatuses($lines));
    }

    public function testAnUnexpectedErrorFailsTheLinesAndReleasesTheLocks(): void
    {
        $lines = [$this->line(1)];
        $elementManager = $this->createStub(ElementManager::class);
        $elementManager->method('getElements')->willThrowException(new RuntimeException('database is gone'));
        $released = [];
        $locks = $this->createStub(ElementRequestLockService::class);
        $locks->method('acquireMany')->willReturn([(string) $lines[0]->id => 'token']);
        $locks->method('releaseMany')->willReturnCallback(static function (array $tokens) use (&$released): void {
            $released = $tokens;
        });

        $this->update($lines, [ElementManager::class => $elementManager, ElementRequestLockService::class => $locks]);

        $this->assertSame([500], $this->getStatuses($lines));
        $this->assertSame([(string) $lines[0]->id => 'token'], $released);
    }

    private function line(int $number, BulkMethod $method = BulkMethod::PATCH): BulkLine
    {
        $line = new BulkLine($number, 0, 0);
        $line->method = $method;
        $line->id = Uuid::generate();
        $this->elements[$line->id->toString()] = (new NodeElement())->setId($line->id)->setLabel('Data');
        $this->writable[] = $line->id->toString();

        return $line;
    }

    /**
     * @param list<BulkLine> $lines
     *
     * @return list<mixed>
     */
    private function getStatuses(array $lines): array
    {
        return array_map(static fn (BulkLine $line): mixed => $line->toResult()['status'], $lines);
    }

    /**
     * @param list<BulkLine>              $lines
     * @param array<class-string, object> $dependencies
     */
    private function update(array $lines, array $dependencies = []): void
    {
        $elementManager = $this->createStub(ElementManager::class);
        $elementManager->method('getElements')->willReturnCallback(fn (array $ids): array => array_values(array_filter(array_map(
            fn (Uuid $id): ?NodeElement => $this->elements[$id->toString()] ?? null,
            $ids
        ))));
        $locks = $this->createStub(ElementRequestLockService::class);
        $locks->method('acquireMany')->willReturnCallback(static fn (array $ids): array => array_fill_keys(array_map(strval(...), $ids), 'token'));
        $updater = $this->createStub(UpdateElementFromRawDataService::class);
        $updater->method('updateElementFromRawData')->willReturnArgument(0);
        $reset = $this->createStub(ResetElementPropertiesService::class);
        $reset->method('resetElementProperties')->willReturnCallback(function (NodeElementInterface $element): NodeElementInterface {
            ++$this->resets;

            return $element;
        });
        $fragmentizer = $this->createStub(ElementFragmentizeService::class);
        $fragmentizer->method('fragmentize')->willReturnCallback(function (NodeElementInterface $element): FragmentGroup {
            $document = (new MongoDocument())->setCollection('Data')->setIdentifier((string) $element->getId());
            $group = $this->createStub(FragmentGroup::class);
            $group->method('getMongoFragment')->willReturn($document);

            return $group;
        });
        $writer = $this->createStub(BulkChunkWriter::class);
        $writer->method('write')->willReturnCallback(fn (): array => ['written' => array_fill_keys($this->writable, 'internal'), 'failures' => []]);

        $this->build(BulkUpdateService::class, $dependencies + [
            ElementManager::class => $elementManager,
            ElementRequestLockService::class => $locks,
            UpdateElementFromRawDataService::class => $updater,
            ResetElementPropertiesService::class => $reset,
            ElementFragmentizeService::class => $fragmentizer,
            BulkChunkWriter::class => $writer,
            BulkProblemService::class => $this->buildProblemService(),
        ])->update(new BulkRequest('[]', Uuid::generate(), null, false), $lines);
    }
}
