<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Command;

use App\Command\BackupCreateCommand;
use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Factory\Type\S3\S3OperationFactory;
use App\Service\Backup\ElementIdPageService;
use App\Service\ElementManager;
use App\Service\ElementService;
use App\Service\ElementToRawService;
use App\Service\S3Service;
use App\Service\StorageService;
use App\Type\NodeElement;
use App\Type\S3\FileOperation;
use App\Type\Uuid;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Laudis\Neo4j\Contracts\ClientInterface;
use Laudis\Neo4j\Databags\SummarizedResult;
use Laudis\Neo4j\Types\CypherMap;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;

/**
 * Covers the file handling of `backup:create` (step 3). The test databases contain no nodes or relations, only
 * elements with files.
 */
#[Small]
#[CoversClass(BackupCreateCommand::class)]
class BackupCreateCommandTest extends TestCase
{
    use ProphecyTrait;

    private const string BACKUP_NAME = 'test-backup';

    private string $storageRoot;
    private Filesystem $backupStorage;

    /** @var list<string> */
    private array $nodeIds = [];

    protected function setUp(): void
    {
        $this->storageRoot = sys_get_temp_dir().'/backup-create-command-test-'.bin2hex(random_bytes(6));
        $this->backupStorage = new Filesystem(new LocalFilesystemAdapter($this->storageRoot));
    }

    /**
     * @SuppressWarnings(PHPMD.ErrorControlOperator)
     */
    protected function tearDown(): void
    {
        $this->backupStorage->deleteDirectory('');
        @rmdir($this->storageRoot);
    }

    /**
     * @param array<string, string>                              $fileContents            element id => content of its file in S3; ids missing from
     *                                                                                    the element manager can be added to $missingElementIds
     * @param string[]                                           $missingElementIds
     * @param string[]                                           $missingFromS3ElementIds element ids which exist, but whose file is missing
     *                                                                                    from S3
     * @param int                                                $uploadCount             number of unfinished `Upload` nodes reported by the
     *                                                                                    database
     * @param array<string, array<string, array<string, mixed>>> $renditions              element id => rendition name => metadata
     */
    private function runCommand(array $fileContents, array $input = [], array $missingElementIds = [], int $uploadCount = 0, array $missingFromS3ElementIds = [], array $renditions = [], array $renditionObjects = []): CommandTester
    {
        $elementManager = $this->prophesize(ElementManager::class);
        $elementManager->getElement(Argument::any())->will(function (array $args) use ($missingElementIds) {
            if (in_array($args[0]->toString(), $missingElementIds, true)) {
                return null;
            }
            $element = new NodeElement();
            $element->setId($args[0]);

            return $element;
        });
        $elementManager->getElements(Argument::any())->will(fn (array $args) => array_map(
            function (Uuid $id) {
                $element = new NodeElement();
                $element->setId($id);
                $element->setLabel('Tag');

                return $element;
            },
            $args[0]
        ));

        $elementIdPageService = $this->prophesize(ElementIdPageService::class);
        $elementIdPageService->getNodeLabels()->willReturn([] === $this->nodeIds ? [] : ['Tag']);
        $elementIdPageService->countNodes(Argument::any())->willReturn(count($this->nodeIds));
        $elementIdPageService->countRelations(Argument::any())->willReturn(0);
        $elementIdPageService->getNodeIdPages('Tag')->willReturn([array_fill_keys($this->nodeIds, 'internal-id')]);
        $elementIdPageService->getRelationTypes()->willReturn([]);
        $elementToRawService = $this->prophesize(ElementToRawService::class);
        $elementToRawService->elementToRaw(Argument::cetera())->will(fn (array $args) => ['type' => 'Tag', 'id' => $args[0]->getId()->toString()]);

        $summaryReference = null;
        $client = $this->prophesize(ClientInterface::class);
        $nodeCount = count($this->nodeIds);
        $client->runStatement(Argument::any())->will(function (array $args) use (&$summaryReference, $fileContents, $uploadCount, $nodeCount) {
            $text = $args[0]->getText();
            if (str_contains($text, ':Upload')) {
                return new SummarizedResult($summaryReference, [new CypherMap(['count' => $uploadCount])]);
            }
            if (str_contains($text, 'MATCH (n) RETURN count(')) {
                return new SummarizedResult($summaryReference, [new CypherMap(['count' => $nodeCount])]);
            }
            if (str_contains($text, 'count(')) {
                return new SummarizedResult($summaryReference, [new CypherMap(['count' => 0])]);
            }
            if (str_contains($text, 'element.id')) {
                return new SummarizedResult($summaryReference, array_map(
                    fn (string $id) => new CypherMap(['element.id' => $id]),
                    array_keys($fileContents)
                ));
            }

            return new SummarizedResult($summaryReference, []);
        });
        $cypherEntityManager = $this->prophesize(CypherEntityManager::class);
        $cypherEntityManager->getClient()->willReturn($client->reveal());

        $elementService = $this->prophesize(ElementService::class);
        $elementService->getFileNameExtension(Argument::any())->willReturn('bin');

        $fileOperationFactory = $this->prophesize(S3OperationFactory::class);
        $fileOperationFactory->createFileOperationFromElement(Argument::any())->will(function (array $args) {
            return new FileOperation('storage', $args[0]->getId()->toString());
        });

        $renditionService = $this->prophesize(\App\Service\Rendition\RenditionService::class);
        $renditionService->getMetadata(Argument::any())->will(fn (array $args) => $renditions[$args[0]->getId()->toString()] ?? []);
        $renditionService->createFileOperation(Argument::cetera())->will(fn (array $args) => new FileOperation('renditions', sprintf('%s/%s.%s', $args[0]->toString(), $args[1], $args[2])));

        $s3Service = $this->prophesize(S3Service::class);
        $s3Service->existsFile(Argument::any())->will(function (array $args) use ($missingFromS3ElementIds) {
            return !in_array($args[0]->getKey(), $missingFromS3ElementIds, true);
        });
        $s3Service->getFileAsResource(Argument::any())->will(function (array $args) use ($fileContents, $renditionObjects) {
            $resource = fopen('php://memory', 'r+');
            fwrite($resource, $fileContents[$args[0]->getKey()] ?? $renditionObjects[$args[0]->getKey()]);
            rewind($resource);

            return $resource;
        });

        $bag = $this->prophesize(ParameterBagInterface::class);
        $bag->get('version')->willReturn('0.0.0-test');

        $command = new BackupCreateCommand(
            $elementManager->reveal(),
            $cypherEntityManager->reveal(),
            $this->backupStorage,
            $elementToRawService->reveal(),
            $elementService->reveal(),
            $renditionService->reveal(),
            $bag->reveal(),
            new StorageService(
                $this->prophesize(EmberNexusConfiguration::class)->reveal(),
                $this->prophesize(Server500LogicErrorExceptionFactory::class)->reveal()
            ),
            $s3Service->reveal(),
            $fileOperationFactory->reveal(),
            $this->prophesize(LoggerInterface::class)->reveal(),
            $elementIdPageService->reveal(),
            $this->prophesize(Server500LogicErrorExceptionFactory::class)->reveal()
        );

        $tester = new CommandTester($command);
        $this->assertSame(Command::SUCCESS, $tester->execute(['name' => self::BACKUP_NAME, ...$input]));

        return $tester;
    }

    /**
     * @return array<string, mixed>
     */
    private function readSummary(): array
    {
        return json_decode($this->backupStorage->read(self::BACKUP_NAME.'/summary.json'), true);
    }

    public function testFilesAreWrittenToBackupAndCountedInSummary(): void
    {
        $idA = Uuid::generate()->toString();
        $idB = Uuid::generate()->toString();

        $tester = $this->runCommand([$idA => 'content a', $idB => '']);

        $this->assertSame('content a', $this->backupStorage->read(sprintf('%s/file/%s.bin', self::BACKUP_NAME, $idA)));
        $this->assertSame('', $this->backupStorage->read(sprintf('%s/file/%s.bin', self::BACKUP_NAME, $idB)));
        $this->assertSame(2, $this->readSummary()['fileCount']);
        $this->assertStringContainsString('Successfully backed up 2 files.', $tester->getDisplay());
    }

    public function testSummaryDoesNotContainTheGraphStructure(): void
    {
        $this->runCommand([]);

        $this->assertArrayNotHasKey('graphStructure', $this->readSummary());
    }

    public function testNodesAreWrittenAsNdjsonByDefault(): void
    {
        $this->nodeIds = [Uuid::generate()->toString(), Uuid::generate()->toString()];

        $this->runCommand([]);

        $this->assertSame(
            sprintf("{\"type\":\"Tag\",\"id\":\"%s\"}\n{\"type\":\"Tag\",\"id\":\"%s\"}\n", ...$this->nodeIds),
            $this->backupStorage->read(self::BACKUP_NAME.'/node/Tag/000.ndjson')
        );
    }

    public function testNodesAreWrittenAsSingleFilesInTheFormatJson(): void
    {
        $this->nodeIds = [Uuid::generate()->toString()];

        $this->runCommand([], ['--format' => 'json', '--pretty' => true]);

        $this->assertStringContainsString(
            "{\n    \"type\": \"Tag\"",
            $this->backupStorage->read(sprintf('%s/node/%s.json', self::BACKUP_NAME, $this->nodeIds[0]))
        );
    }

    public function testPrettyPrintRequiresTheFormatJson(): void
    {
        $this->expectException(LogicException::class);
        $this->runCommand([], ['--pretty' => true]);
    }

    public function testUnknownFormatIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->runCommand([], ['--format' => 'csv']);
    }

    public function testNoFilesOptionSkipsFileExport(): void
    {
        $id = Uuid::generate()->toString();

        $tester = $this->runCommand([$id => 'content'], ['--no-files' => true]);

        $this->assertSame([], $this->backupStorage->listContents(self::BACKUP_NAME.'/file', true)->toArray());
        $this->assertSame(0, $this->readSummary()['fileCount']);
        $this->assertStringContainsString('File backup skipped.', $tester->getDisplay());
    }

    public function testRenditionsAreWrittenToBackupAndCounted(): void
    {
        $id = Uuid::generate()->toString();

        $tester = $this->runCommand(
            [$id => 'file'],
            [],
            renditionObjects: [$id.'/thumbnail.webp' => 'thumb', $id.'/preview.v2.' => 'preview'],
            renditions: [$id => ['thumbnail' => ['extension' => 'webp'], 'preview.v2' => ['extension' => '']]]
        );

        $this->assertSame('thumb', $this->backupStorage->read(sprintf('%s/rendition/%s/thumbnail.webp', self::BACKUP_NAME, $id)));
        $this->assertSame('preview', $this->backupStorage->read(sprintf('%s/rendition/%s/preview.v2.bin', self::BACKUP_NAME, $id)));
        $this->assertSame(2, $this->readSummary()['renditionCount']);
        $this->assertStringContainsString('Successfully backed up 2 renditions.', $tester->getDisplay());
    }

    public function testNoRenditionsOptionSkipsRenditionExport(): void
    {
        $id = Uuid::generate()->toString();

        $tester = $this->runCommand(
            [$id => 'file'],
            ['--no-renditions' => true],
            renditionObjects: [$id.'/thumbnail.webp' => 'thumb'],
            renditions: [$id => ['thumbnail' => ['extension' => 'webp']]]
        );

        $this->assertSame([], $this->backupStorage->listContents(self::BACKUP_NAME.'/rendition', true)->toArray());
        $this->assertSame(0, $this->readSummary()['renditionCount']);
        $this->assertStringContainsString('Rendition backup skipped.', $tester->getDisplay());
    }

    public function testRenditionMissingFromS3IsSkipped(): void
    {
        $id = Uuid::generate()->toString();

        $this->runCommand(
            [$id => 'file'],
            [],
            missingFromS3ElementIds: [$id.'/thumbnail.webp'],
            renditions: [$id => ['thumbnail' => ['extension' => 'webp']]]
        );

        $this->assertSame(0, $this->readSummary()['renditionCount']);
    }

    public function testBackupWithoutFilesReportsSkippedFileBackup(): void
    {
        $tester = $this->runCommand([]);

        $this->assertSame(0, $this->readSummary()['fileCount']);
        $this->assertStringContainsString('Found 0 files.', $tester->getDisplay());
        $this->assertStringContainsString('File backup skipped.', $tester->getDisplay());
    }

    public function testFileOfVanishedElementIsSkipped(): void
    {
        $present = Uuid::generate()->toString();
        $vanished = Uuid::generate()->toString();

        $this->runCommand([$present => 'a', $vanished => 'b'], [], [$vanished]);

        $this->assertTrue($this->backupStorage->fileExists(sprintf('%s/file/%s.bin', self::BACKUP_NAME, $present)));
        $this->assertFalse($this->backupStorage->fileExists(sprintf('%s/file/%s.bin', self::BACKUP_NAME, $vanished)));
    }

    public function testFileMissingFromS3IsSkipped(): void
    {
        $present = Uuid::generate()->toString();
        $missingFromS3 = Uuid::generate()->toString();

        $tester = $this->runCommand(
            [$present => 'a', $missingFromS3 => 'b'],
            [],
            [],
            0,
            [$missingFromS3]
        );

        $this->assertTrue($this->backupStorage->fileExists(sprintf('%s/file/%s.bin', self::BACKUP_NAME, $present)));
        $this->assertFalse($this->backupStorage->fileExists(sprintf('%s/file/%s.bin', self::BACKUP_NAME, $missingFromS3)));
        $this->assertSame(1, $this->readSummary()['fileCount']);
        $this->assertStringContainsString('Successfully backed up 1 files.', $tester->getDisplay());
    }

    public function testUnfinishedUploadsTriggerWarning(): void
    {
        $tester = $this->runCommand([], uploadCount: 3);

        $this->assertStringContainsString('Found 3 unfinished upload(s)', $tester->getDisplay());
        $this->assertStringContainsString('abandoned', $tester->getDisplay());
    }

    public function testUnfinishedUploadsWarningIsShownWithoutFileExportToo(): void
    {
        $tester = $this->runCommand([], ['--no-files' => true], uploadCount: 1);

        $this->assertStringContainsString('Found 1 unfinished upload(s)', $tester->getDisplay());
        $this->assertStringContainsString('File backup skipped.', $tester->getDisplay());
    }

    public function testNoWarningWithoutUnfinishedUploads(): void
    {
        $tester = $this->runCommand([]);

        $this->assertStringNotContainsString('unfinished upload', $tester->getDisplay());
    }
}
