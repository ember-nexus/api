<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Bulk;

use App\Security\AuthProvider;
use App\Service\Bulk\BulkCreationService;
use App\Service\Bulk\BulkDeletionService;
use App\Service\Bulk\BulkProblemService;
use App\Service\Bulk\BulkRequestParser;
use App\Service\Bulk\BulkRequestService;
use App\Service\Bulk\BulkUpdateService;
use App\Service\ElementTypeService;
use App\Service\ExternalId\ExternalIdParser;
use App\Service\RequestContentService;
use App\Type\Bulk\BulkLine;
use App\Type\Bulk\BulkRequest;
use App\Type\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;

#[Small]
#[CoversClass(BulkRequestService::class)]
#[CoversClass(BulkRequestParser::class)]
class BulkRequestServiceTest extends TestCase
{
    use BulkTestTrait;

    /**
     * @var array<string, true> ids of the elements which the stubbed writers know
     */
    private array $existing = [];
    /**
     * @var list<list<int>> line numbers of the chunks in which nodes were created
     */
    private array $chunks = [];
    private int $lookups = 0;

    public function testRelationToANodeSucceedsIfOnlyADuplicateOfItsCreationWasRejected(): void
    {
        [$a, $b] = [Uuid::generate()->toString(), Uuid::generate()->toString()];

        $results = $this->handle([
            ['type' => 'Data', 'id' => $a],
            ['type' => 'Data', 'id' => $a],
            ['type' => 'Data', 'id' => $b],
            ['type' => 'RELATED', 'start' => $a, 'end' => $b],
        ]);

        $this->assertSame([201, 400, 201, 201], array_column($results, 'status'));
    }

    public function testRelationToANodeSucceedsIfItsDeletionWasRejected(): void
    {
        [$a, $b] = [Uuid::generate()->toString(), Uuid::generate()->toString()];
        $this->existing = [$a => true, $b => true];

        $results = $this->handle([
            ['method' => 'PATCH', 'id' => $a, 'data' => ['name' => 'x']],
            ['method' => 'DELETE', 'id' => $a],
            ['type' => 'RELATED', 'start' => $a, 'end' => $b],
        ]);

        $this->assertSame([204, 400, 201], array_column($results, 'status'));
    }

    public function testRelationSucceedsIfItsNodeExistsAlready(): void
    {
        [$a, $b] = [Uuid::generate()->toString(), Uuid::generate()->toString()];
        $this->existing = [$a => true];

        $results = $this->handle([
            ['type' => 'Data', 'id' => $a],
            ['type' => 'Data', 'id' => $b],
            ['type' => 'RELATED', 'start' => $a, 'end' => $b],
        ]);

        $this->assertSame([500, 201, 201], array_column($results, 'status'));
    }

    public function testRelationFailsIfItsNodeCouldNotBeCreatedOrIsDeleted(): void
    {
        [$a, $b] = [Uuid::generate()->toString(), Uuid::generate()->toString()];
        $this->existing = [$b => true];

        $results = $this->handle([
            ['type' => 'Broken', 'id' => $a],
            ['method' => 'DELETE', 'id' => $b],
            ['type' => 'RELATED', 'start' => $a, 'end' => $a],
            ['type' => 'RELATED', 'start' => $b, 'end' => $b],
        ]);

        $this->assertSame([500, 204, 424, 424], array_column($results, 'status'));
    }

    public function testEachNodeOfFailedCreationsIsLookedUpOnlyOnce(): void
    {
        $a = Uuid::generate()->toString();
        $this->existing = [$a => true];

        $results = $this->handle([
            ['type' => 'Data', 'id' => $a],
            ...array_fill(0, 5, ['type' => 'RELATED', 'start' => $a, 'end' => $a]),
        ]);

        $this->assertSame([500, 201, 201, 201, 201, 201], array_column($results, 'status'));
        $this->assertSame(1, $this->lookups);
    }

    public function testAnInvalidLineStillTargetsItsElement(): void
    {
        $a = Uuid::generate()->toString();
        $this->existing = [$a => true];

        $results = $this->handle([
            ['method' => 'PATCH', 'id' => $a],
            ['method' => 'DELETE', 'id' => $a],
            ['method' => 'DELETE', 'id' => $a, 'data' => []],
        ]);

        $this->assertSame([400, 400, 400], array_column($results, 'status'));
        $this->assertStringContainsString('already targeted by line 1', $results[1]['problem']['detail']);
        $this->assertStringContainsString('not allowed', $results[2]['problem']['detail']);
    }

    public function testChunksAreLimitedByTheNumberOfTheirBytes(): void
    {
        $big = ['type' => 'Data', 'data' => ['text' => str_repeat('a', intdiv(BulkRequestService::CHUNK_BYTES, 2) - 100)]];
        $huge = ['type' => 'Data', 'data' => ['text' => str_repeat('a', BulkRequestService::CHUNK_BYTES)]];

        $this->handle([$big, $big, $big, $huge, ['type' => 'Data']]);

        $this->assertSame([[1, 2], [3], [4], [5]], $this->chunks);
    }

    /**
     * @param list<array<string, mixed>> $lines
     *
     * @return list<array<string, mixed>>
     */
    private function handle(array $lines): array
    {
        $problemService = $this->buildProblemService();
        $content = $this->createStub(RequestContentService::class);
        $content->method('getContent')->willReturn(implode("\n", array_map(static fn (array $line): string => \Safe\json_encode($line), $lines)));
        $authProvider = $this->createStub(AuthProvider::class);
        $authProvider->method('getUserId')->willReturn(Uuid::generate());
        $typeService = $this->createStub(ElementTypeService::class);
        $typeService->method('elementExists')->willReturnCallback(function (Uuid $id): bool {
            ++$this->lookups;

            return isset($this->existing[$id->toString()]);
        });

        $creationService = $this->createStub(BulkCreationService::class);
        $creationService->method('createNodes')->willReturnCallback(function (BulkRequest $request, array $chunk) use ($problemService): void {
            /** @var list<BulkLine> $chunk */
            $this->chunks[] = array_map(static fn (BulkLine $line): int => $line->number, $chunk);
            foreach ($chunk as $line) {
                $id = (string) $line->id?->toString();
                if ('Broken' === $line->type || isset($this->existing[$id])) {
                    $problemService->failLine($line, new RuntimeException('refused'));
                    $request->failedNodeIds[$id] = true;
                    continue;
                }
                $this->existing[$id] = true;
                $line->succeed(201);
            }
        });
        $succeed = static function (int $status): callable {
            return static function (BulkRequest $request, array $chunk) use ($status): void {
                /** @var list<BulkLine> $chunk */
                foreach ($chunk as $line) {
                    $line->succeed($status);
                }
            };
        };
        $creationService->method('createRelations')->willReturnCallback($succeed(201));
        $updateService = $this->createStub(BulkUpdateService::class);
        $updateService->method('update')->willReturnCallback($succeed(204));
        $deletionService = $this->createStub(BulkDeletionService::class);
        $deletionService->method('delete')->willReturnCallback($succeed(204));

        $response = $this->build(BulkRequestService::class, [
            AuthProvider::class => $authProvider,
            ElementTypeService::class => $typeService,
            RequestContentService::class => $content,
            BulkRequestParser::class => $this->build(BulkRequestParser::class, [BulkProblemService::class => $problemService, ExternalIdParser::class => $this->build(ExternalIdParser::class, [])]),
            BulkProblemService::class => $problemService,
            BulkCreationService::class => $creationService,
            BulkUpdateService::class => $updateService,
            BulkDeletionService::class => $deletionService,
        ])->handle(new Request(), null);

        /** @var array{results: list<array<string, mixed>>} $body */
        $body = \Safe\json_decode((string) $response->getContent(), true);

        return $body['results'];
    }
}
