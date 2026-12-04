<?php

declare(strict_types=1);

namespace App\Command;

use App\Contract\NodeElementInterface;
use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Factory\Type\S3\S3OperationFactory;
use App\Helper\Regex;
use App\Service\ElementManager;
use App\Service\ElementService;
use App\Service\ElementToRawService;
use App\Service\S3Service;
use App\Service\Schema\BuiltInSchemaProvider;
use App\Service\Schema\MigrationService;
use App\Service\StorageService;
use App\Style\EmberNexusStyle;
use App\Trait\CommandInputTrait;
use App\Type\Uuid;
use Laudis\Neo4j\Databags\Statement;
use League\Flysystem\FilesystemOperator;
use LogicException;
use Psr\Log\LoggerInterface;
use Safe\DateTime;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;
use Throwable;

use function Safe\gethostname;

/**
 * @psalm-suppress PropertyNotSetInConstructor $io
 */
#[AsCommand(name: 'backup:create', description: 'Creates a new backup.')]
class BackupCreateCommand extends Command
{
    use CommandInputTrait;

    private int $nodeCount = 0;
    private int $relationCount = 0;
    private int $fileCount = 0;
    private int $skippedNodeCount = 0;
    private int $skippedRelationCount = 0;
    private int $skippedFileCount = 0;
    private int $schemaCount = 0;
    private string $backupName = '';
    private int $pageSize = 10;
    private bool $prettyPrint = false;
    private bool $exportFiles = true;

    private EmberNexusStyle $io;

    public function __construct(
        private ElementManager $elementManager,
        private CypherEntityManager $cypherEntityManager,
        #[Target('backup.storage')]
        private FilesystemOperator $backupStorage,
        private ElementToRawService $elementToRawService,
        private ElementService $elementService,
        private ParameterBagInterface $bag,
        private StorageService $storageService,
        private S3Service $s3Service,
        private S3OperationFactory $s3OperationFactory,
        private LoggerInterface $logger,
        private Server500LogicErrorExceptionFactory $server500LogicErrorExceptionFactory,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument(
            'name',
            InputArgument::OPTIONAL,
            'Name of the backup, defaults to the current timestamp.',
            (new DateTime())->format('YmdHis')
        );
        $this->addOption(
            'pretty',
            'p',
            InputOption::VALUE_NEGATABLE,
            'Activates pretty print of JSON.',
            false
        );
        $this->addOption(
            'no-files',
            null,
            InputOption::VALUE_NEGATABLE,
            'Disable file export.'
        );
    }

    protected function createInvalidInputException(string $detail): Throwable
    {
        return $this->server500LogicErrorExceptionFactory->createFromTemplate($detail);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->io = new EmberNexusStyle($input, $output);

        $this->backupName = $this->checkBackupName($this->getStringArgument($input, 'name'));
        $this->prettyPrint = $this->isOptionActive($input, 'pretty');
        $this->exportFiles = !$this->isOptionActive($input, 'no-files');
        $this->io->title('Backup Create');
        $this->createBackupFolders();
        $this->initCount();
        $this->warnAboutUnfinishedUploads();

        $this->backupNodes();
        $this->backupRelations();
        $this->backupFiles();
        $this->writeSummary();

        $this->io->finalMessage('Backup finished successfully.');

        return Command::SUCCESS;
    }

    private function writeSummary(): void
    {
        $data = [
            'backupCreated' => (new DateTime())->format('Y-m-d H:i:s e'),
            'nodeCount' => $this->nodeCount - $this->skippedNodeCount - $this->schemaCount,
            'schemaCount' => $this->schemaCount,
            'relationCount' => $this->relationCount - $this->skippedRelationCount,
            'fileCount' => $this->fileCount - $this->skippedFileCount,
            'hostname' => gethostname(),
            'version' => $this->bag->get('version'),
        ];
        $this->backupStorage->write(sprintf(
            '/%s/summary.json',
            $this->backupName
        ),
            \Safe\json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)
        );
    }

    private function backupNodes(): void
    {
        $this->io->startSection('Step 1 of 3: Backing up Nodes');
        $this->io->writeln(sprintf(
            'Found <info>%d</info> nodes.',
            $this->nodeCount
        ));
        $progressBar = $this->io->createProgressBarInInteractiveTerminal($this->nodeCount);
        $progressBar?->display();
        $nextPage = true;
        $currentPage = 0;
        while ($nextPage) {
            $rawNodeIds = $this->cypherEntityManager->getClient()->runStatement(
                Statement::create(
                    'MATCH (n) RETURN n.id ORDER BY n.id SKIP $skip LIMIT $limit',
                    [
                        'skip' => $currentPage * $this->pageSize,
                        'limit' => $this->pageSize,
                    ]
                )
            );
            if (count($rawNodeIds) < $this->pageSize) {
                $nextPage = false;
            }
            $nodeIds = [];
            foreach ($rawNodeIds->toArray() as $rawNodeId) {
                $rawNodeIdContent = $rawNodeId->get('n.id');
                if (!is_string($rawNodeIdContent)) {
                    throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property n.id as string, not %s.', get_debug_type($rawNodeIdContent))); // @codeCoverageIgnore
                }
                $nodeIds[] = Uuid::fromString($rawNodeIdContent);
            }

            foreach ($nodeIds as $nodeId) {
                $node = $this->elementManager->getNode($nodeId);
                if (null === $node) {
                    // node was deleted concurrently while the backup was running; skip it.
                    // $this->nodeCount is left untouched since getNodePath() derives the sharding
                    // depth from it, which must stay stable across the whole run.
                    ++$this->skippedNodeCount;
                    continue;
                }
                $data = $this->elementToRawService->elementToRaw($node, false);
                if (BuiltInSchemaProvider::MIGRATION_LABEL === $node->getLabel()) {
                    $data = $this->withoutMigrationStatements($data);
                }
                $json = \Safe\json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | ($this->prettyPrint ? JSON_PRETTY_PRINT : 0));
                $schemaPath = $this->getSchemaPath($node);
                if (null !== $schemaPath) {
                    // schemas are loaded before all other nodes, so they are not part of the node folder
                    ++$this->schemaCount;
                    $this->backupStorage->write($schemaPath, $json);
                    continue;
                }
                $path = $this->getNodePath($nodeId);
                $this->backupStorage->write($path, $json);
            }

            ++$currentPage;
            $progressBar?->advance(count($nodeIds));
            $progressBar?->display();
        }
        $progressBar?->clear();
        $this->io->stopSection(sprintf(
            'Successfully backed up <info>%d</info> nodes.',
            $this->nodeCount - $this->skippedNodeCount
        ));
    }

    /**
     * Statements are planned again when the backup is loaded, an old one must never run.
     *
     * @param array<array-key, mixed> $raw
     *
     * @return array<array-key, mixed>
     *
     * @psalm-suppress MixedAssignment
     * @psalm-suppress MixedArgument
     */
    private function withoutMigrationStatements(array $raw): array
    {
        $properties = $raw['data'] ?? null;
        if (is_array($properties) && is_array($properties['_steps'] ?? null)) {
            $properties['_steps'] = MigrationService::withoutStatements($properties['_steps']);
            $raw['data'] = $properties;
        }

        return $raw;
    }

    private function backupRelations(): void
    {
        $this->io->startSection('Step 2 of 3: Backing up Relations');
        $this->io->writeln(sprintf(
            'Found <info>%d</info> relations.',
            $this->relationCount
        ));
        $progressBar = $this->io->createProgressBarInInteractiveTerminal($this->relationCount);
        $progressBar?->display();
        $nextPage = true;
        $currentPage = 0;
        while ($nextPage) {
            $rawRelationIds = $this->cypherEntityManager->getClient()->runStatement(
                Statement::create(
                    'MATCH ()-[r]->() RETURN r.id ORDER BY r.id SKIP $skip LIMIT $limit',
                    [
                        'skip' => $currentPage * $this->pageSize,
                        'limit' => $this->pageSize,
                    ]
                )
            );
            if (count($rawRelationIds) < $this->pageSize) {
                $nextPage = false;
            }
            $relationIds = [];
            foreach ($rawRelationIds->toArray() as $rawRelationId) {
                $rawRelationIdContent = $rawRelationId->get('r.id');
                if (!is_string($rawRelationIdContent)) {
                    throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property r.id as string, not %s.', get_debug_type($rawRelationIdContent))); // @codeCoverageIgnore
                }
                $relationIds[] = Uuid::fromString($rawRelationIdContent);
            }

            foreach ($relationIds as $relationId) {
                $relation = $this->elementManager->getRelation($relationId);
                if (null === $relation) {
                    // relation was deleted concurrently while the backup was running; skip it.
                    // $this->relationCount is left untouched since getRelationPath() derives the
                    // sharding depth from it, which must stay stable across the whole run.
                    ++$this->skippedRelationCount;
                    continue;
                }
                $data = $this->elementToRawService->elementToRaw($relation, false);
                $json = \Safe\json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | ($this->prettyPrint ? JSON_PRETTY_PRINT : 0));
                $path = $this->getRelationPath($relationId);
                $this->backupStorage->write($path, $json);
            }

            ++$currentPage;
            $progressBar?->advance(count($relationIds));
            $progressBar?->display();
        }
        $progressBar?->clear();
        $this->io->stopSection(sprintf(
            'Successfully backed up <info>%d</info> relations.',
            $this->relationCount - $this->skippedRelationCount
        ));
    }

    private function backupFiles(): void
    {
        $this->io->startSection('Step 3 of 3: Backing up Files');

        if (false === $this->exportFiles) {
            $this->io->stopSection('File backup skipped.');

            return;
        }

        $rawFileElements = $this->cypherEntityManager->getClient()->runStatement(
            Statement::create(
                'MATCH (n) WHERE n.hasFile = true RETURN n.id AS `element.id` '.
                'UNION ALL '.
                'MATCH ()-[r]->() WHERE r.hasFile = true RETURN r.id AS `element.id`'
            )
        );

        $fileElementIds = [];
        foreach ($rawFileElements->toArray() as $row) {
            $fileElementIds[] = $row->get('element.id');
        }

        $this->fileCount = count($fileElementIds);

        $this->io->writeln(sprintf(
            'Found <info>%d</info> files.',
            $this->fileCount
        ));

        if (0 === $this->fileCount) {
            $this->io->stopSection('File backup skipped.');

            return;
        }

        $progressBar = $this->io->createProgressBarInInteractiveTerminal($this->fileCount);
        $progressBar?->display();

        foreach ($fileElementIds as $rawElementId) {
            if (!is_string($rawElementId)) {
                throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property element.id as string, not %s.', get_debug_type($rawElementId))); // @codeCoverageIgnore
            }
            $elementId = Uuid::fromString($rawElementId);
            $element = $this->elementManager->getElement($elementId);

            if (null === $element) {
                // element was deleted concurrently while the backup was running; skip it.
                // $this->fileCount is left untouched since getFilePath() derives the sharding
                // depth from it, which must stay stable across the whole run.
                ++$this->skippedFileCount;
                $progressBar?->advance();
                continue;
            }

            $fileOperation = $this->s3OperationFactory->createFileOperationFromElement($element);
            if (!$this->s3Service->existsFile($fileOperation)) {
                $this->logger->notice(sprintf(
                    "Element with id '%s' is missing its file in S3, skipping it in the backup.",
                    $elementId->toString()
                ));
                ++$this->skippedFileCount;
                $progressBar?->advance();
                continue;
            }
            $resource = $this->s3Service->getFileAsResource($fileOperation);
            $extension = $this->elementService->getFileNameExtension($element);

            $this->backupStorage->writeStream(
                $this->getFilePath($elementId, $extension),
                $resource
            );

            $progressBar?->advance();
        }

        $progressBar?->clear();
        $this->io->stopSection(sprintf(
            'Successfully backed up <info>%d</info> files.',
            $this->fileCount - $this->skippedFileCount
        ));
    }

    private function getNodePath(Uuid $nodeId): string
    {
        $levels = max(0, (int) ceil(log($this->nodeCount, 256)) - 1);

        return sprintf(
            '%s/node/%s.json',
            $this->backupName,
            $this->storageService->uuidToNestedFolderStructure($nodeId, $levels)
        );
    }

    /**
     * The schemas are stored in one flat folder and named by their type, null for all other nodes. A schema whose name
     * can't be used as file name stays in the node folder, where it is loaded like any other node.
     */
    private function getSchemaPath(NodeElementInterface $node): ?string
    {
        if (BuiltInSchemaProvider::SCHEMA_LABEL !== $node->getLabel() || !$node->hasProperty('name')) {
            return null;
        }
        $name = $node->getProperty('name');
        if (!is_string($name) || 1 !== \Safe\preg_match(Regex::TYPE, $name)) {
            return null;
        }

        return sprintf('%s/schema/%s.json', $this->backupName, $name);
    }

    private function getRelationPath(Uuid $relationId): string
    {
        $levels = max(0, (int) ceil(log($this->relationCount, 256)) - 1);

        return sprintf(
            '%s/relation/%s.json',
            $this->backupName,
            $this->storageService->uuidToNestedFolderStructure($relationId, $levels)
        );
    }

    private function getFilePath(Uuid $elementId, string $extension): string
    {
        $levels = max(0, (int) ceil(log($this->fileCount, 256)) - 1);

        return $this->storageService->appendExtension(
            sprintf(
                '%s/file/%s',
                $this->backupName,
                $this->storageService->uuidToNestedFolderStructure($elementId, $levels)
            ),
            $extension
        );
    }

    private function checkBackupName(string $backupName): string
    {
        $backupName = trim($backupName);

        $forbiddenNames = ['', '.', '..'];
        if (in_array($backupName, $forbiddenNames)) {
            throw new LogicException(sprintf("Backup name can not be '%s'", $backupName));
        }

        if ($this->backupStorage->directoryExists($backupName)) {
            throw new LogicException(sprintf('Backup with name %s already exists', $backupName));
        }

        return $backupName;
    }

    private function createBackupFolders(): void
    {
        $this->io->writeln(sprintf("Creating backup <info>%s</info> in folder <info>./var/backup</info>\n", $this->backupName));

        $this->backupStorage->createDirectory($this->backupName);
        $this->backupStorage->createDirectory($this->backupName.'/schema');
        $this->backupStorage->createDirectory($this->backupName.'/node');
        $this->backupStorage->createDirectory($this->backupName.'/relation');
        $this->backupStorage->createDirectory($this->backupName.'/file');
    }

    /**
     * Independent of `--no-files`: chunks of unfinished uploads live in the upload bucket, which is never backed up.
     */
    private function warnAboutUnfinishedUploads(): void
    {
        $uploadCount = $this->cypherEntityManager->getClient()->runStatement(
            Statement::create('MATCH (n:Upload) RETURN count(n) as count')
        )->first()->get('count');
        if (!is_int($uploadCount)) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property count as int, not %s.', get_debug_type($uploadCount))); // @codeCoverageIgnore
        }
        if ($uploadCount > 0) {
            $this->io->warning(sprintf('Found %d unfinished upload(s). Their already uploaded chunks are not part of the backup, so these uploads are abandoned and can not be resumed after loading the backup.', $uploadCount));
        }
    }

    private function initCount(): void
    {
        $rawNodeCount = $this->cypherEntityManager->getClient()->runStatement(
            Statement::create('MATCH (n) RETURN count(n) as count')
        )->first()->get('count');
        if (!is_int($rawNodeCount)) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property count as int, not %s.', get_debug_type($rawNodeCount))); // @codeCoverageIgnore
        }
        $this->nodeCount = $rawNodeCount;
        $rawRelationCount = $this->cypherEntityManager->getClient()->runStatement(
            Statement::create('MATCH ()-[r]->() RETURN count(r) as count')
        )->first()->get('count');
        if (!is_int($rawRelationCount)) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property count as int, not %s.', get_debug_type($rawRelationCount))); // @codeCoverageIgnore
        }
        $this->relationCount = $rawRelationCount;
    }
}
