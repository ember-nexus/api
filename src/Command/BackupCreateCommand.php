<?php

declare(strict_types=1);

namespace App\Command;

use App\Contract\NodeElementInterface;
use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Factory\Type\S3\S3OperationFactory;
use App\Helper\Regex;
use App\Service\Backup\ElementIdPageService;
use App\Service\ElementManager;
use App\Service\ElementService;
use App\Service\ElementToRawService;
use App\Service\Rendition\RenditionService;
use App\Service\S3Service;
use App\Service\Schema\BuiltInSchemaProvider;
use App\Service\Schema\MigrationService;
use App\Service\StorageService;
use App\Style\EmberNexusStyle;
use App\Trait\CommandInputTrait;
use App\Type\Backup\BackupFormat;
use App\Type\Backup\NdjsonWriter;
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
    private BackupFormat $format = BackupFormat::NDJSON;
    private bool $prettyPrint = false;
    private bool $exportFiles = true;
    private bool $exportRenditions = true;
    private int $renditionCount = 0;

    private EmberNexusStyle $io;

    public function __construct(
        private ElementManager $elementManager,
        private CypherEntityManager $cypherEntityManager,
        #[Target('backup.storage')]
        private FilesystemOperator $backupStorage,
        private ElementToRawService $elementToRawService,
        private ElementService $elementService,
        private RenditionService $renditionService,
        private ParameterBagInterface $bag,
        private StorageService $storageService,
        private S3Service $s3Service,
        private S3OperationFactory $s3OperationFactory,
        private LoggerInterface $logger,
        private ElementIdPageService $elementIdPageService,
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
            'format',
            null,
            InputOption::VALUE_REQUIRED,
            "How nodes and relations are stored: 'ndjson' (one file per type and 500 elements) or 'json' (one file per element).",
            BackupFormat::NDJSON->value
        );
        $this->addOption(
            'pretty',
            'p',
            InputOption::VALUE_NEGATABLE,
            "Activates pretty print of JSON, only for the format 'json'.",
            false
        );
        $this->addOption(
            'no-files',
            null,
            InputOption::VALUE_NEGATABLE,
            'Disable file export.'
        );
        $this->addOption(
            'renditions',
            null,
            InputOption::VALUE_NEGATABLE,
            'Include the renditions (thumbnails, ...): their objects and the `_renditions` metadata of elements. With --no-renditions both are left out, so that no metadata points to a missing object; renditions are generated again on demand. Default: include.'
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
        $rawFormat = $this->getNullableStringOption($input, 'format') ?? BackupFormat::NDJSON->value;
        $this->format = BackupFormat::tryFrom($rawFormat) ?? throw new LogicException(sprintf("Unknown format '%s', expected 'ndjson' or 'json'", $rawFormat));
        if ($this->prettyPrint && BackupFormat::JSON !== $this->format) {
            throw new LogicException("The option --pretty requires --format=json, lines of NDJSON files can't be pretty printed");
        }
        $this->exportFiles = !$this->isOptionActive($input, 'no-files');
        $this->exportRenditions = false !== $input->getOption('renditions');
        $this->io->title('Backup Create');
        $this->createBackupFolders();
        $this->initCount();
        $this->warnAboutUnfinishedUploads();

        $this->backupNodes();
        $this->backupRelations();
        $this->backupFiles();
        $this->backupRenditions();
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
            'renditionCount' => $this->renditionCount,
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
        $writer = new NdjsonWriter($this->backupStorage, $this->backupName.'/node');
        $written = 0;
        foreach ($this->elementIdPageService->getNodeLabels() as $label) {
            $writer->expectElements($label, $this->elementIdPageService->countNodes($label));
            foreach ($this->elementIdPageService->getNodeIdPages($label) as $rawNodeIds) {
                foreach ($this->elementManager->getElements(array_map(Uuid::fromString(...), array_keys($rawNodeIds))) as $node) {
                    if (!($node instanceof NodeElementInterface)) {
                        continue; // @codeCoverageIgnore
                    }
                    $data = $this->withoutRenditionsIfExcluded($this->elementToRawService->elementToRaw($node, false));
                    if (BuiltInSchemaProvider::MIGRATION_LABEL === $node->getLabel()) {
                        $data = $this->withoutMigrationStatements($data);
                    }
                    $json = $this->encodeElement($data);
                    ++$written;
                    $schemaPath = $this->getSchemaPath($node);
                    if (null !== $schemaPath) {
                        // schemas are loaded before all other nodes, so they are not part of the node folder
                        ++$this->schemaCount;
                        $this->backupStorage->write($schemaPath, $json);
                        continue;
                    }
                    $nodeId = $node->getId();
                    if (BackupFormat::NDJSON === $this->format) {
                        $writer->add($label, $json);
                    } elseif (null !== $nodeId) {
                        $this->backupStorage->write($this->getNodePath($nodeId), $json);
                    }
                }
                $progressBar?->advance(count($rawNodeIds));
                $progressBar?->display();
            }
        }
        $writer->finish();
        // nodes which were deleted while the backup was running are not part of it. $this->nodeCount is left untouched
        // since getNodePath() derives the sharding depth from it, which must stay stable across the whole run.
        $this->skippedNodeCount = max(0, $this->nodeCount - $written);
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

    /**
     * @param array<array-key, mixed> $raw
     *
     * @return array<array-key, mixed>
     *
     * @psalm-suppress MixedAssignment
     */
    private function withoutRenditionsIfExcluded(array $raw): array
    {
        if ($this->exportRenditions || !is_array($raw['data'] ?? null)) {
            return $raw;
        }
        unset($raw['data'][RenditionService::PROPERTY]);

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
        $writer = new NdjsonWriter($this->backupStorage, $this->backupName.'/relation');
        $written = 0;
        foreach ($this->elementIdPageService->getRelationTypes() as $type) {
            $writer->expectElements($type, $this->elementIdPageService->countRelations($type));
            foreach ($this->elementIdPageService->getRelationIdPages($type) as $rawRelationIds) {
                foreach ($this->elementManager->getElements(array_map(Uuid::fromString(...), array_keys($rawRelationIds))) as $relation) {
                    $json = $this->encodeElement($this->withoutRenditionsIfExcluded($this->elementToRawService->elementToRaw($relation, false)));
                    ++$written;
                    $relationId = $relation->getId();
                    if (BackupFormat::NDJSON === $this->format) {
                        $writer->add($type, $json);
                    } elseif (null !== $relationId) {
                        $this->backupStorage->write($this->getRelationPath($relationId), $json);
                    }
                }
                $progressBar?->advance(count($rawRelationIds));
                $progressBar?->display();
            }
        }
        $writer->finish();
        // relations which were deleted while the backup was running are not part of it, see backupNodes()
        $this->skippedRelationCount = max(0, $this->relationCount - $written);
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

    /**
     * The objects of the renditions are stored as `rendition/<folders>/<element id>/<name>.<extension>`, the metadata is
     * part of the elements.
     */
    private function backupRenditions(): void
    {
        $this->io->startSection('Backing up Renditions');
        if (!$this->exportRenditions) {
            $this->io->stopSection('Rendition backup skipped.');

            return;
        }
        $rawElementIds = $this->cypherEntityManager->getClient()->runStatement(
            Statement::create(
                'MATCH (n) WHERE n.hasFile = true RETURN n.id AS `element.id` '.
                'UNION ALL '.
                'MATCH ()-[r]->() WHERE r.hasFile = true RETURN r.id AS `element.id`'
            )
        );
        $elementIds = [];
        foreach ($rawElementIds->toArray() as $row) {
            $elementId = $row->get('element.id');
            if (is_string($elementId)) {
                $elementIds[] = Uuid::fromString($elementId);
            }
        }
        $levels = count($elementIds) > 1 ? max(0, (int) ceil(log(count($elementIds), 256)) - 1) : 0;
        foreach ($elementIds as $elementId) {
            $element = $this->elementManager->getElement($elementId);
            if (null === $element) {
                continue;
            }
            foreach ($this->renditionService->getMetadata($element) as $name => $metadata) {
                $extension = is_string($metadata['extension'] ?? null) ? $metadata['extension'] : '';
                $fileOperation = $this->renditionService->createFileOperation($elementId, $name, $extension);
                if (!$this->s3Service->existsFile($fileOperation)) {
                    $this->logger->notice(sprintf("Rendition '%s' of element '%s' is missing in S3, skipping it in the backup.", $name, $elementId->toString()));
                    continue;
                }
                $this->backupStorage->writeStream(
                    $this->getRenditionPath($elementId, $name, $extension, $levels),
                    $this->s3Service->getFileAsResource($fileOperation)
                );
                ++$this->renditionCount;
            }
        }
        $this->io->stopSection(sprintf('Successfully backed up <info>%d</info> renditions.', $this->renditionCount));
    }

    private function getRenditionPath(Uuid $elementId, string $name, string $extension, int $levels): string
    {
        return sprintf(
            '%s/rendition/%s/%s',
            $this->backupName,
            $this->storageService->uuidToNestedFolderStructure($elementId, $levels),
            $this->storageService->appendExtension($name, '' === $extension ? 'bin' : $extension)
        );
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function encodeElement(array $data): string
    {
        return \Safe\json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | ($this->prettyPrint ? JSON_PRETTY_PRINT : 0));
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
        if (in_array($backupName, $forbiddenNames, true)) {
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
        $this->backupStorage->createDirectory($this->backupName.'/rendition');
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
