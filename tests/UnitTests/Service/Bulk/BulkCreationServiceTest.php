<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Bulk;

use App\Service\Bulk\BulkAccessPrimingService;
use App\Service\Bulk\BulkCreationService;
use App\Service\Bulk\BulkProblemService;
use App\Type\Bulk\BulkLine;
use App\Type\Bulk\BulkMethod;
use App\Type\Bulk\BulkRequest;
use App\Type\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[Small]
#[CoversClass(BulkCreationService::class)]
class BulkCreationServiceTest extends TestCase
{
    use BulkTestTrait;

    public function testAnErrorBeforeTheWriteFailsTheLinesInsteadOfTheRequest(): void
    {
        $priming = $this->createStub(BulkAccessPrimingService::class);
        $priming->method('primeNodes')->willThrowException(new RuntimeException('database is gone'));
        $line = new BulkLine(1, 0, 0);
        $line->method = BulkMethod::POST;
        $line->id = Uuid::generate();
        $line->type = 'RELATED';
        $line->startId = Uuid::generate();
        $line->endId = Uuid::generate();

        $this->build(BulkCreationService::class, [
            BulkAccessPrimingService::class => $priming,
            BulkProblemService::class => $this->buildProblemService(),
        ])->createRelations(new BulkRequest('', Uuid::generate(), null, false), [$line]);

        $this->assertSame(500, $line->toResult()['status']);
        $this->assertSame('The element was not written.', $line->toResult()['problem']['detail']);
    }
}
