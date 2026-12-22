<?php

declare(strict_types=1);

namespace App\Command;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\DependencyInjection\DeactivatableTraceableEventDispatcher;
use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Factory\Type\S3\S3OperationFactory;
use App\Helper\JsonObjectHelper;
use App\Helper\Regex;
use App\Helper\SchemaTypeNameHelper;
use App\Service\AppStateService;
use App\Service\Backup\BackupSearchAccessService;
use App\Service\Backup\BulkElementCreationService;
use App\Service\ElementManager;
use App\Service\FileHashService;
use App\Service\FileSizeLimitService;
use App\Service\GraphStructureService;
use App\Service\Index\IndexEnsurer;
use App\Service\MaintenanceLockService;
use App\Service\Mphf\MphfBuildService;
use App\Service\RawToElementService;
use App\Service\Rendition\RenditionService;
use App\Service\S3Service;
use App\Service\Schema\MigrationService;
use App\Service\Schema\SchemaImmediateApplyService;
use App\Service\Schema\SchemaService;
use App\Service\StorageService;
use App\Service\UserRoleService;
use App\Style\EmberNexusStyle;
use App\Trait\CommandInputTrait;
use App\Type\AppStateType;
use App\Type\Backup\BackupElementReader;
use App\Type\MaintenanceLock;
use App\Type\MaintenanceLockType;
use App\Type\Schema\MigrationStatus;
use App\Type\Uuid;
use Laudis\Neo4j\Databags\Statement;
use League\Flysystem\FilesystemOperator;
use LogicException;
use Predis\Client;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;
use Throwable;

/**
 * @psalm-suppress PropertyNotSetInConstructor $io
 *
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 *
 * @psalm-suppress MixedAssignment
 * @psalm-suppress MixedReturnStatement
 * @psalm-suppress MixedArgument
 */
#[AsCommand(name: 'backup:load', description: 'Loads a local backup into the empty database.')]
class BackupLoadCommand extends Command
{
    use CommandInputTrait;
    /** A batch is also written when its elements are this big, whatever their count. */
    private const int MAX_BATCH_BYTES = 33_554_432;

    private string $backupName;
    private int $relationCount = 0;
    private int $fileCount = 0;
    private int $nodeCount = 0;
    private int $pageSize = 500;
    private bool $skipVerify = false;
    private bool $loadRenditions = true;
    private int $futureTimestampCount = 0;

    /**
     * Node labels and relation types of the backup, null for backups from before the summary contained them.
     *
     * @var array{nodeTypes: string[], relationTypes: string[]}|null
     */
    private ?array $graphStructure = null;

    /**
     * Whether the graph structure names all node labels and relation types of the backup. True for the structure of a
     * summary, false for the structure derived from the schemas of the backup: types which never got a schema are
     * missing there, their indices are created after their elements are loaded.
     */
    private bool $graphStructureIsComplete = false;

    /**
     * Raw schema nodes of the backup, which is the content of its `schema` folder.
     *
     * @var list<array<string, mixed>>
     */
    private array $schemas = [];

    private EmberNexusStyle $io;

    public function __construct(
        private ElementManager $elementManager,
        private CypherEntityManager $cypherEntityManager,
        private Client $redisClient,
        #[Target('backup.storage')]
        private FilesystemOperator $backupStorage,
        private RawToElementService $rawToElementService,
        private EventDispatcherInterface $eventDispatcher,
        private AppStateService $appStateService,
        private S3Service $s3Service,
        private S3OperationFactory $s3OperationFactory,
        private FileSizeLimitService $fileSizeLimitService,
        private FileHashService $fileHashService,
        private RenditionService $renditionService,
        private StorageService $storageService,
        private LoggerInterface $logger,
        private MaintenanceLockService $maintenanceLockService,
        private IndexEnsurer $indexEnsurer,
        private MphfBuildService $mphfBuildService,
        private GraphStructureService $graphStructureService,
        private ParameterBagInterface $bag,
        private SchemaService $schemaService,
        private SchemaImmediateApplyService $schemaImmediateApplyService,
        private MigrationService $migrationService,
        private BulkElementCreationService $bulkElementCreationService,
        private BackupSearchAccessService $backupSearchAccessService,
        private Server500LogicErrorExceptionFactory $server500LogicErrorExceptionFactory,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('name', InputArgument::REQUIRED, 'Name of the backup');
        $this->addOption('skip-mphf-build', null, InputOption::VALUE_NONE, 'Do not build the element type index after loading; run mphf:build afterwards instead');
        $this->addOption('renditions', null, InputOption::VALUE_NEGATABLE, 'Load the renditions (thumbnails, ...) and the `_renditions` metadata of the elements. With --no-renditions both are left out, renditions are generated again on demand. Default: load.');
        $this->addOption('skip-verify', null, InputOption::VALUE_NONE, "Skip verifying file contents against their stored 'file.hash' values");
    }

    protected function createInvalidInputException(string $detail): Throwable
    {
        return $this->server500LogicErrorExceptionFactory->createFromTemplate($detail);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->appStateService->setAppState(AppStateType::LOADING_BACKUP);
        $this->io = new EmberNexusStyle($input, $output);

        $this->io->title('Backup Load');

        $this->checkDatabaseIsEmpty();

        if ($this->eventDispatcher instanceof DeactivatableTraceableEventDispatcher) {
            $this->eventDispatcher->deactivate();
        }

        $this->backupName = $this->checkBackupName($this->getStringArgument($input, 'name'));
        $this->skipVerify = $this->isOptionActive($input, 'skip-verify');
        $this->loadRenditions = false !== $input->getOption('renditions');

        $this->loadSummary();
        $this->readSchemas();
        $duplicates = $this->findTypesWhichDifferOnlyInCase();
        if ([] !== $duplicates) {
            $this->io->error(sprintf('Unable to load the backup, type names have to be unique regardless of their case: %s. Rename the types in the backup first.', implode(', ', array_map(static fn (array $pair): string => sprintf("'%s' and '%s'", $pair[0], $pair[1]), $duplicates))));

            return Command::FAILURE;
        }

        /** @var MaintenanceLock[] $locks */
        $locks = [];
        foreach ([MaintenanceLockType::DATABASE, MaintenanceLockType::DATABASE_INDICES, MaintenanceLockType::MPHF] as $lockType) {
            // a second reset is refused right away. The others are only held for a moment or by a build of the scheduler,
            // which does not start a new one while the database lock is held, so waiting for them is worth it
            $lock = MaintenanceLockType::DATABASE === $lockType
                ? $this->maintenanceLockService->claim($lockType)
                : $this->maintenanceLockService->claimWhenFree($lockType);
            if (null === $lock) {
                foreach ($locks as $heldLock) {
                    $this->maintenanceLockService->release($heldLock);
                }
                $this->io->error(sprintf('Unable to load the backup, another maintenance task holds lock:maintenance:%s.', $lockType->value));

                return Command::FAILURE;
            }
            $locks[] = $lock;
        }

        try {
            $this->prepareIndices();
            $this->loadSchemas();
            $this->loadNodes();
            $this->ensureIndicesIfUnknownStructure(true);
            $this->loadRelations();
            $this->ensureIndicesIfUnknownStructure(false);
            $this->loadFiles();
            $this->loadRenditionObjects();
            $this->afterBackupTasks();
            $this->syncSchemas();
            $this->replanMigrations();
            $this->reportUuidConversion();
            $this->reportRolesOfAnonymousUser();
        } finally {
            // the Redis flush at the end of afterBackupTasks() removes the locks already; releasing is then a no-op
            foreach ($locks as $lock) {
                $this->maintenanceLockService->release($lock);
            }
        }

        if (!$this->isOptionActive($input, 'skip-mphf-build')) {
            $this->buildMphf();
        }

        $this->io->finalMessage('Backup successfully loaded.');

        return Command::SUCCESS;
    }

    private function loadNodes(): void
    {
        $this->io->startSection('Step 1 of 4: Loading Nodes');
        $progressBar = $this->io->createProgressBarInInteractiveTerminal($this->nodeCount);
        $progressBar?->display();
        $batch = [];
        $batchBytes = 0;
        $totalCount = 0;
        foreach ((new BackupElementReader($this->backupStorage))->read($this->backupName.'/node') as $location => $json) {
            try {
                $nodeElement = $this->rawToElementService->rawToElement($this->decodeJsonObject($json, $location, true), true);
            } catch (Throwable $e) {
                $this->logger->error(sprintf('Unable to load node from %s: %s', $location, $e->getMessage()));

                throw $e;
            }
            $this->warnIfIdIsInFuture($nodeElement->getId());
            $batch[] = $nodeElement;
            $batchBytes += strlen($json);
            if (count($batch) >= $this->pageSize || $batchBytes >= self::MAX_BATCH_BYTES) {
                $this->bulkElementCreationService->create($batch);
                $progressBar?->advance(count($batch));
                $totalCount += count($batch);
                $batch = [];
                $batchBytes = 0;
            }
        }
        $this->bulkElementCreationService->create($batch);
        $progressBar?->advance(count($batch));
        $totalCount += count($batch);
        $progressBar?->clear();
        $this->io->stopSection(sprintf(
            'Loaded <info>%d</info> nodes.',
            $totalCount
        ));
    }

    /**
     * The summary names all node labels and relation types, so the id indices exist before the first element is
     * written and neither nodes nor relations are ever matched without them.
     */
    private function prepareIndices(): void
    {
        if (null === $this->graphStructure) {
            return;
        }
        $this->io->writeln('  Creating node and relation id indices...');
        $this->graphStructureService->setStructure($this->graphStructure['nodeTypes'], $this->graphStructure['relationTypes']);
        $this->indexEnsurer->ensure(nodes: true, relations: true, awaitSeconds: IndexEnsurer::DEFAULT_AWAIT_SECONDS, readStructure: false);
    }

    /**
     * Backups without a graph structure in the summary: the indices are created once the elements of a kind are
     * loaded, so they are online before the next step.
     */
    private function ensureIndicesIfUnknownStructure(bool $nodes): void
    {
        if ($this->graphStructureIsComplete) {
            return;
        }
        $this->io->writeln(sprintf('  Creating %s id indices...', $nodes ? 'node' : 'relation'));
        $this->indexEnsurer->ensure(nodes: $nodes, relations: !$nodes, awaitSeconds: IndexEnsurer::DEFAULT_AWAIT_SECONDS);
    }

    private function buildMphf(): void
    {
        $this->io->startSection('Building element type index');
        try {
            // loading a backup means the instance has no traffic, so there are no requests which the build has to wait for
            $result = $this->mphfBuildService->build(fn (string $line) => $this->io->writeln('  '.$line), concurrentRequests: false);
        } catch (Throwable $throwable) {
            $this->io->warning(sprintf('The backup is loaded, but building the type index failed (run mphf:build to retry): %s', $throwable->getMessage()));
            $this->io->stopSection('Type index not built.');

            return;
        }
        $this->io->stopSection($result->isSkipped() ? sprintf('Skipped: %s.', (string) $result->getMessage()) : sprintf('Built <info>%s</info> with %d ids.', (string) $result->getVersion(), $result->getKeyCount()));
    }

    private function loadRelations(): void
    {
        $this->io->startSection('Step 2 of 4: Loading Relations');
        $progressBar = $this->io->createProgressBarInInteractiveTerminal($this->relationCount);
        $progressBar?->display();
        $batch = [];
        $batchBytes = 0;
        $totalCount = 0;
        $skippedCount = 0;
        foreach ((new BackupElementReader($this->backupStorage))->read($this->backupName.'/relation') as $location => $json) {
            try {
                $relationElement = $this->rawToElementService->rawToElement($this->decodeJsonObject($json, $location, true), true);
                $this->warnIfIdIsInFuture($relationElement->getId());
                $batch[] = $relationElement;
            } catch (Throwable $e) {
                // one broken relation, e.g. invalid JSON or an invalid id, must not abort the whole restore
                ++$skippedCount;
                $this->reportFileError(sprintf(
                    'Unable to load relation from %s; skipping relation: %s: %s',
                    $location,
                    $e::class,
                    $e->getMessage()
                ));
                continue;
            }
            $batchBytes += strlen($json);
            if (count($batch) >= $this->pageSize || $batchBytes >= self::MAX_BATCH_BYTES) {
                $this->bulkElementCreationService->create($batch);
                $progressBar?->advance(count($batch));
                $totalCount += count($batch);
                $batch = [];
                $batchBytes = 0;
            }
        }
        $this->bulkElementCreationService->create($batch);
        $progressBar?->advance(count($batch));
        $totalCount += count($batch);
        $progressBar?->clear();
        $this->io->stopSection(sprintf(
            'Loaded <info>%d</info> relations%s.',
            $totalCount,
            0 === $skippedCount ? '' : sprintf(', skipped <error>%d</error> broken relations', $skippedCount)
        ));
    }

    private function parseFilenameAsUuidFromPath(string $path, bool $extensionIsOptional = false): false|Uuid
    {
        $filename = basename($path);
        $parts = explode('.', $filename, 2);
        if (2 !== count($parts) && !$extensionIsOptional) {
            return false;
        }
        $name = $parts[0];
        if (!\Safe\preg_match(Regex::UUID, $name)) {
            return false;
        }

        return Uuid::fromString($name);
    }

    /**
     * Backups may contain ids with timestamps in the future, e.g. if they were created on a machine with a wrong
     * clock; they are imported anyway.
     */
    private function warnIfIdIsInFuture(?Uuid $id): void
    {
        if (null === $id) {
            return;
        }
        if ($id->getTimestampMs() <= Uuid::nowMs() + RawToElementService::FUTURE_TOLERANCE_MS) {
            return;
        }
        ++$this->futureTimestampCount;
        $this->logger->warning(sprintf('Element id %s of backup contains a timestamp in the future.', $id->toString()));
    }

    private function reportUuidConversion(): void
    {
        if ($this->futureTimestampCount > 0) {
            $this->io->warning(sprintf('%d element ids of the backup contain a timestamp in the future; they were imported as they are.', $this->futureTimestampCount));
        }
    }

    /**
     * The anonymous user can not be assigned roles, and never has capabilities. Role assignments are part of backups
     * though, so a backup of another instance, or a manipulated one, may contain some. They are loaded as they are, but
     * reported. The anonymous user may not exist (yet), because the environment and the backup are not in sync.
     */
    private function reportRolesOfAnonymousUser(): void
    {
        $rawAnonymousUserId = $this->bag->get('anonymousUserUUID');
        if (!is_string($rawAnonymousUserId) || !Uuid::isValid($rawAnonymousUserId)) {
            return;
        }
        $anonymousUser = $this->elementManager->getNode(Uuid::fromString($rawAnonymousUserId));
        if (null === $anonymousUser || !$anonymousUser->hasProperty(UserRoleService::PROPERTY_NAME)) {
            return;
        }
        $roles = $anonymousUser->getProperty(UserRoleService::PROPERTY_NAME);
        if (!is_array($roles) || 0 === count($roles)) {
            return;
        }
        $message = sprintf('The configured anonymous user (%s) has role assignments in the loaded backup. The anonymous user never has capabilities, so they grant nothing; remove them to clean up the data.', $rawAnonymousUserId);
        $this->logger->warning($message);
        $this->io->warning($message);
    }

    /**
     * A skipped file leaves its element with hasFile=true but without S3 object, so it is reported as error on the
     * console and in the logs.
     */
    private function reportFileError(string $message): void
    {
        $this->logger->error($message);
        $this->io->error($message);
    }

    /**
     * Problems with a single file are reported instead of thrown, so that one bad file does not abort the restore.
     */
    private function loadFile(string $path, Uuid $fileId): bool
    {
        $element = $this->elementManager->getElement($fileId);
        if (null === $element) {
            $this->reportFileError(sprintf(
                'Found file in backup without corresponding element; can not import file: %s',
                $path
            ));

            return false;
        }

        try {
            $contentLength = $this->backupStorage->fileSize($path);
            if ($this->fileSizeLimitService->exceedsMaxFileSize($contentLength)) {
                $this->reportFileError(sprintf(
                    "File is %d bytes, which exceeds the configured 'file.maxFileSizeInBytes' of %d; skipping file: %s",
                    $contentLength,
                    $this->fileSizeLimitService->getMaxFileSizeInBytes(),
                    $path
                ));

                return false;
            }

            $hashError = $this->skipVerify ? null : $this->verifyFileHashes($element, $path);
            if (null !== $hashError) {
                $this->reportFileError(sprintf('%s; skipping file: %s', $hashError, $path));

                return false;
            }

            $resource = $this->backupStorage->readStream($path);
            $uploadFileOperation = $this->s3OperationFactory->createUploadFileOperationFromElementAndResource($element, $resource, $contentLength);
            $this->s3Service->uploadFile($uploadFileOperation);
        } catch (Throwable $e) {
            $this->reportFileError(sprintf(
                'Failed to upload file %s: %s',
                $path,
                $e->getMessage()
            ));

            return false;
        }

        return true;
    }

    /**
     * @return string|null error message, or null if all hashes match
     */
    private function verifyFileHashes(NodeElementInterface|RelationElementInterface $element, string $path): ?string
    {
        $expectedHashes = $this->fileHashService->getVerifiableHashesFromFileProperty(
            $element->hasProperty('file') ? $element->getProperty('file') : null
        );
        if ([] === $expectedHashes) {
            return "Element has no verifiable 'file.hash' property";
        }

        $resource = $this->backupStorage->readStream($path);
        try {
            $actualHashes = $this->fileHashService->calculateHashesFromResource($resource, array_keys($expectedHashes));
        } finally {
            \Safe\fclose($resource);
        }

        foreach ($expectedHashes as $algorithm => $expectedHash) {
            if (!hash_equals($expectedHash, $actualHashes[$algorithm])) {
                return sprintf(
                    "File content does not match 'file.hash.%s' (expected %s, got %s)",
                    $algorithm,
                    $expectedHash,
                    $actualHashes[$algorithm]
                );
            }
        }

        return null;
    }

    private function loadFiles(): void
    {
        $this->io->startSection('Step 3 of 4: Loading Files');
        if ($this->skipVerify) {
            $this->io->warning("File hash verification is disabled (--skip-verify); file contents are not checked against 'file.hash'.");
        }
        $progressBar = $this->io->createProgressBarInInteractiveTerminal($this->fileCount);
        $progressBar?->display();
        $files = $this->backupStorage->listContents($this->backupName.'/file/', true);
        $pageCount = 0;
        $totalCount = 0;
        $failedCount = 0;
        foreach ($files as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $path = $file->path();
            // files without extension are stored without a trailing dot
            $fileId = $this->parseFilenameAsUuidFromPath($path, true);
            if (false === $fileId) {
                continue;
            }
            if (!$this->loadFile($path, $fileId)) {
                ++$failedCount;
                continue;
            }

            ++$pageCount;
            if ($pageCount >= $this->pageSize) {
                $progressBar?->advance($pageCount);
                $totalCount += $pageCount;
                $pageCount = 0;
            }
        }
        $this->elementManager->flush();
        $progressBar?->advance($pageCount);
        $progressBar?->clear();
        $totalCount += $pageCount;
        if ($failedCount > 0) {
            $this->io->stopSection(sprintf(
                'Loaded <info>%d</info> files, <comment>%d</comment> could not be loaded and their elements still reference a missing file (see errors above).',
                $totalCount,
                $failedCount
            ));

            return;
        }
        $this->io->stopSection(sprintf(
            'Loaded <info>%d</info> files.',
            $totalCount
        ));
    }

    /**
     * The objects of renditions are stored as `rendition/<folders>/<element id>/<name>.<extension>`; the metadata of the
     * elements decides which rendition a file is. A problem with a single object is reported, so that one bad object does
     * not abort the restore; `rendition:check` lists the renditions which are missing afterwards.
     */
    private function loadRenditionObjects(): void
    {
        $this->io->startSection('Loading Renditions');
        if (!$this->loadRenditions) {
            $this->io->stopSection('Rendition load skipped.');

            return;
        }
        $loaded = 0;
        $failed = 0;
        foreach ($this->backupStorage->listContents($this->backupName.'/rendition/', true) as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $path = $file->path();
            $elementId = $this->parseElementIdFromRenditionPath($path);
            if (false === $elementId) {
                continue;
            }
            if ($this->loadRenditionObject($path, $elementId)) {
                ++$loaded;
            } else {
                ++$failed;
            }
        }
        $this->io->stopSection(0 === $failed
            ? sprintf('Loaded <info>%d</info> renditions.', $loaded)
            : sprintf('Loaded <info>%d</info> renditions, <comment>%d</comment> could not be loaded (see errors above).', $loaded, $failed));
    }

    private function parseElementIdFromRenditionPath(string $path): false|Uuid
    {
        $segments = explode('/', $path);
        try {
            return Uuid::fromString($segments[count($segments) - 2] ?? '');
        } catch (Throwable) {
            return false;
        }
    }

    private function loadRenditionObject(string $path, Uuid $elementId): bool
    {
        $element = $this->elementManager->getElement($elementId);
        if (null === $element) {
            $this->reportFileError(sprintf('Found rendition in backup without corresponding element; can not import rendition: %s', $path));

            return false;
        }
        $fileName = basename($path);
        foreach ($this->renditionService->getMetadata($element) as $name => $metadata) {
            $extension = is_string($metadata['extension'] ?? null) ? $metadata['extension'] : '';
            if ($fileName !== $this->storageService->appendExtension($name, '' === $extension ? 'bin' : $extension)) {
                continue;
            }
            try {
                $contentLength = $this->backupStorage->fileSize($path);
                $resource = $this->backupStorage->readStream($path);
                $hash = $this->hashResource($resource);
                if (!$this->skipVerify && !hash_equals('sha256:'.$hash, is_string($metadata['hash'] ?? null) ? $metadata['hash'] : '')) {
                    $this->reportFileError(sprintf('Rendition content does not match its stored hash; skipping rendition: %s', $path));

                    return false;
                }
                $mimeType = is_string($metadata['mimeType'] ?? null) ? $metadata['mimeType'] : 'application/octet-stream';
                $this->s3Service->uploadFile($this->s3OperationFactory->createRenditionUploadFileOperation($elementId, $name, $extension, $this->backupStorage->readStream($path), $contentLength, $mimeType));

                return true;
            } catch (Throwable $throwable) {
                $this->reportFileError(sprintf('Failed to upload rendition %s: %s', $path, $throwable->getMessage()));

                return false;
            }
        }
        $this->reportFileError(sprintf('Found rendition in backup which is not part of the metadata of its element; skipping rendition: %s', $path));

        return false;
    }

    /**
     * @param resource $resource
     */
    private function hashResource(mixed $resource): string
    {
        $context = hash_init('sha256');
        hash_update_stream($context, $resource);
        \Safe\fclose($resource);

        return hash_final($context);
    }

    /**
     * Nobody runs the migrations which were queued or running when the backup was created, and their locks do not exist
     * anymore. They are pending again and have to be requested again.
     */
    private function resetMigrations(): void
    {
        $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            'MATCH (m:Migration) WHERE m.status IN $statuses SET m.status = $pending REMOVE m.queuedAt',
            ['statuses' => [MigrationStatus::QUEUED->value, MigrationStatus::RUNNING->value], 'pending' => MigrationStatus::PENDING->value]
        ));
    }

    private function afterBackupTasks(): void
    {
        $this->io->startSection('Step 4 of 4: After Backup Tasks');

        $this->resetMigrations();
        $this->backupSearchAccessService->updateAllElements();

        $this->redisClient->flushdb();
        // everything which was cached while loading is gone; read the structure of the loaded database fresh
        $this->graphStructureService->refresh();

        $this->io->stopSection('Finished all after backup tasks.');
    }

    private function checkBackupName(string $backupName): string
    {
        $backupName = trim($backupName);

        if ('' === $backupName) {
            throw new LogicException("Backup name can not be ''");
        }

        if ('.' === $backupName) {
            throw new LogicException("Backup name can not be '.'");
        }

        if ('..' === $backupName) {
            throw new LogicException("Backup name can not be '..'");
        }

        if (!$this->backupStorage->directoryExists($backupName)) {
            throw new LogicException(sprintf("Backup with the name '%s' does not exist", $backupName));
        }

        return $backupName;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJsonObject(string $json, string $location, bool $isElement = false): array
    {
        // the properties of elements keep their empty objects, see JsonObjectHelper
        $data = $isElement ? JsonObjectHelper::decode($json, 2) : \Safe\json_decode($json, true);
        if (!is_array($data)) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf("Expected file '%s' of backup to contain a JSON object, got %s.", $location, get_debug_type($data)));
        }

        /** @var array<string, mixed> $data */
        if (!$isElement) {
            return $data;
        }
        if (!$this->loadRenditions && is_array($data['data'] ?? null)) {
            // without the objects no metadata may point to them
            unset($data['data'][RenditionService::PROPERTY]);
        }

        /** @var array<string, mixed> $data */
        return self::renameLegacyDateProperties($data);
    }

    /**
     * Backups of earlier versions store the properties `createdAt` and `updatedAt` as `created` and `updated`.
     *
     * @param array<string, mixed> $element
     *
     * @return array<string, mixed>
     */
    public static function renameLegacyDateProperties(array $element): array
    {
        if (!isset($element['data']) || !is_array($element['data'])) {
            return $element;
        }
        foreach (['created' => 'createdAt', 'updated' => 'updatedAt'] as $legacyName => $name) {
            if (array_key_exists($legacyName, $element['data']) && !array_key_exists($name, $element['data'])) {
                $element['data'][$name] = $element['data'][$legacyName];
                unset($element['data'][$legacyName]);
            }
        }

        return $element;
    }

    /**
     * @param array<string, mixed> $summary
     */
    private function getCountFromSummary(array $summary, string $key): int
    {
        if (!array_key_exists($key, $summary)) {
            return 0;
        }
        $count = $summary[$key];
        if (!is_numeric($count)) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf("Expected property '%s' of backup summary to be numeric, not %s.", $key, get_debug_type($count)));
        }

        return (int) $count;
    }

    private function loadSummary(): void
    {
        if (!$this->backupStorage->fileExists($this->backupName.'/summary.json')) {
            throw new LogicException(sprintf("Backup with the name '%s' does not contain a summary.json", $this->backupName));
        }
        $data = $this->decodeJsonObject($this->backupStorage->read($this->backupName.'/summary.json'), $this->backupName.'/summary.json');
        $this->checkBackupVersion($data);
        $this->nodeCount = $this->getCountFromSummary($data, 'nodeCount');
        $this->relationCount = $this->getCountFromSummary($data, 'relationCount');
        $this->fileCount = $this->getCountFromSummary($data, 'fileCount');
        $this->graphStructure = $this->getGraphStructureFromSummary($data);
        $this->graphStructureIsComplete = null !== $this->graphStructure;
    }

    /**
     * Reads the schemas of the backup, which are the first thing which is loaded. They name all types which have a
     * schema, so the structure of backups without a summary structure is taken from them.
     */
    private function readSchemas(): void
    {
        $this->schemas = [];
        $names = [];
        foreach ((new BackupElementReader($this->backupStorage))->read($this->backupName.'/schema', false) as $location => $json) {
            $data = $this->decodeJsonObject($json, $location);
            $this->schemas[] = $data;
            $schemaData = $data['data'] ?? null;
            if (is_array($schemaData) && is_string($schemaData['name'] ?? null)) {
                $names[] = ['name' => $schemaData['name'], 'kind' => $schemaData['kind'] ?? null];
            }
        }
        if (null !== $this->graphStructure || [] === $names) {
            return;
        }
        $this->graphStructure = [
            'nodeTypes' => array_values(array_map(static fn (array $schema): string => $schema['name'], array_filter($names, static fn (array $schema): bool => !in_array($schema['kind'], ['relation', 'default'], true)))),
            'relationTypes' => array_values(array_map(static fn (array $schema): string => $schema['name'], array_filter($names, static fn (array $schema): bool => 'relation' === $schema['kind']))),
        ];
    }

    /**
     * Search indices and other database objects are named after the types in lower case, so types which differ only in
     * their case would share them. The types are known from the summary or from the schemas of the backup.
     *
     * @return list<array{string, string}>
     */
    private function findTypesWhichDifferOnlyInCase(): array
    {
        $names = [...($this->graphStructure['nodeTypes'] ?? []), ...($this->graphStructure['relationTypes'] ?? [])];
        foreach ($this->schemas as $schema) {
            $data = $schema['data'] ?? null;
            $name = is_array($data) ? ($data['name'] ?? null) : null;
            if (is_string($name)) {
                $names[] = $name;
            }
        }

        return SchemaTypeNameHelper::findCaseInsensitiveDuplicates(array_values(array_unique($names)));
    }

    /**
     * The schemas are loaded before any other element: afterwards, the types of the loaded elements already have their
     * schema, and the schema of a type is never created implicitly while the backup is loaded.
     */
    private function loadSchemas(): void
    {
        if ([] === $this->schemas) {
            return;
        }
        $this->io->writeln('  Loading schemas...');
        $this->schemaService->setImplicitCreationEnabled(false);
        /** @var list<string> $names */
        $names = [];
        try {
            foreach ($this->schemas as $data) {
                $this->elementManager->create($this->rawToElementService->rawToElement($data, true));
                $schemaData = $data['data'] ?? null;
                if (is_array($schemaData) && is_string($schemaData['name'] ?? null)) {
                    $names[] = $schemaData['name'];
                }
            }
            $this->elementManager->flush();
        } finally {
            $this->schemaService->setImplicitCreationEnabled(true);
        }
        foreach ($names as $name) {
            $this->schemaService->forget($name);
        }
        $this->applyAdditiveSteps($names);
        $this->io->writeln(sprintf('  Loaded <info>%d</info> schemas.', count($this->schemas)));
        $this->schemas = [];
    }

    /**
     * Prepares Elasticsearch and MongoDB for the loaded schemas before any element is written, so that the first
     * elements of a type don't create their index with a dynamic mapping. Failures are logged, migrations report them.
     *
     * @param array<array-key, mixed> $names
     */
    private function applyAdditiveSteps(array $names): void
    {
        $applied = 0;
        foreach ($names as $name) {
            $schema = is_string($name) ? $this->schemaService->getStored($name) : null;
            if (null !== $schema) {
                $applied += $this->schemaImmediateApplyService->apply($schema);
            }
        }
        $this->io->writeln(sprintf('  Applied <info>%d</info> additive schema steps.', $applied));
    }

    /**
     * Creates the schemas of the types which do not have one yet, e.g. in backups from before schemas existed, and
     * repairs the built-in schemas: the definitions of the code win over the ones of the backup.
     */
    private function syncSchemas(): void
    {
        $this->io->writeln('  Syncing schemas...');
        $result = $this->schemaService->sync();
        $this->io->writeln(sprintf('  Created <info>%d</info> schemas, repaired <info>%d</info> built-in schemas.', $result['created'], $result['updated']));
    }

    /**
     * Backups contain no statements of migrations: the migrations which can still run get new steps for the current
     * schemas and databases.
     */
    private function replanMigrations(): void
    {
        $result = $this->migrationService->replanAfterBackupLoad();
        $this->io->writeln(sprintf('  Planned <info>%d</info> migrations again, cancelled <info>%d</info> migrations with nothing left to do.', $result['replanned'], $result['cancelled']));
    }

    /**
     * Backups of versions before 0.2.0 use UUIDv4 ids and `CREATED` relations, which are not loaded; `backup:convert`
     * migrates them. Backups without a version, and of development builds, cannot be classified and are loaded.
     *
     * @param array<string, mixed> $summary
     */
    private function checkBackupVersion(array $summary): void
    {
        $version = $summary['version'] ?? null;
        if (!is_string($version) || 1 !== \Safe\preg_match('/^v?(\d+\.\d+\.\d+)/', trim($version), $matches) || !isset($matches[1])) {
            return;
        }
        if (version_compare($matches[1], BackupConvertCommand::FIRST_NEW_FORMAT_VERSION, '<')) {
            throw new LogicException(sprintf("Backup '%s' was created with version %s, which uses an older format than %s. Convert it first: php bin/console backup:convert %s, then load the converted backup.", $this->backupName, $version, BackupConvertCommand::FIRST_NEW_FORMAT_VERSION, $this->backupName));
        }
    }

    /**
     * @param array<string, mixed> $summary
     *
     * @return array{nodeTypes: string[], relationTypes: string[]}|null
     */
    private function getGraphStructureFromSummary(array $summary): ?array
    {
        if (!array_key_exists('graphStructure', $summary)) {
            return null;
        }
        /** @psalm-suppress MixedAssignment */
        $structure = $summary['graphStructure'];
        $types = [];
        foreach (['nodeTypes', 'relationTypes'] as $key) {
            $list = is_array($structure) ? ($structure[$key] ?? null) : null;
            if (!is_array($list) || !array_is_list($list)) {
                throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf("Expected property 'graphStructure.%s' of backup summary to be a list of strings.", $key));
            }
            $checked = [];
            /** @psalm-suppress MixedAssignment */
            foreach ($list as $type) {
                if (!is_string($type) || '' === $type) {
                    throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf("Expected property 'graphStructure.%s' of backup summary to be a list of strings.", $key));
                }
                $checked[] = $type;
            }
            $types[$key] = $checked;
        }

        return ['nodeTypes' => $types['nodeTypes'], 'relationTypes' => $types['relationTypes']];
    }

    private function checkDatabaseIsEmpty(): void
    {
        $nodeCount = $this->cypherEntityManager->getClient()->runStatement(
            Statement::create('MATCH (n) RETURN count(n) as count')
        )->first()->get('count');
        $relationCount = $this->cypherEntityManager->getClient()->runStatement(
            Statement::create('MATCH ()-[r]->() RETURN count(r) as count')
        )->first()->get('count');
        if ($nodeCount > 0 || $relationCount > 0) {
            throw new LogicException('Loading backups into non-empty databases is not supported');
        }
    }
}
