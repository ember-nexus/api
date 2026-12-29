<?php

declare(strict_types=1);

namespace App\Command;

use App\Helper\CypherHelper;
use App\Helper\ElasticsearchClientHelper;
use App\Service\IdempotencyResponseStore;
use App\Service\Index\IndexEnsurer;
use App\Service\MaintenanceLockService;
use App\Service\Mphf\MphfStorageService;
use App\Service\Mphf\SystemBucketService;
use App\Service\Schema\Neo4jMigrationPlanner;
use App\Service\Schema\SchemaCacheService;
use App\Service\Worker\WorkerQueueService;
use App\Style\EmberNexusStyle;
use App\Trait\CommandInputTrait;
use App\Type\MaintenanceLock;
use App\Type\MaintenanceLockType;
use App\Type\RabbitMQQueueType;
use AsyncAws\S3\S3Client;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Laudis\Neo4j\Databags\Statement;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use Predis\Client;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;
use Syndesi\ElasticEntityManager\Type\EntityManager as ElasticEntityManager;
use Syndesi\MongoEntityManager\Type\EntityManager as MongoEntityManager;
use Throwable;

/**
 * @psalm-suppress PropertyNotSetInConstructor
 */
#[AsCommand(name: 'database:drop', description: 'Resets all connected databases.')]
class DatabaseDropCommand extends Command
{
    use CommandInputTrait;

    private const int MAX_S3_DELETE_ITERATIONS = 10000;

    private EmberNexusStyle $io;

    public function __construct(
        private CypherEntityManager $cypherEntityManager,
        private MongoEntityManager $mongoEntityManager,
        private ElasticEntityManager $elasticEntityManager,
        private Client $redisClient,
        private AMQPStreamConnection $amqpStreamConnection,
        private S3Client $s3Client,
        private EmberNexusConfiguration $emberNexusConfiguration,
        private MaintenanceLockService $maintenanceLockService,
        private IndexEnsurer $indexEnsurer,
        private SystemBucketService $systemBucketService,
        private SchemaCacheService $schemaCacheService,
    ) {
        parent::__construct();
    }

    public function configure(): void
    {
        $this->addOption(
            'force',
            'f',
            InputOption::VALUE_NEGATABLE,
            'If enabled, command will not ask for manual confirmation.',
            false
        );
        $this->addOption(
            'no-files',
            null,
            InputOption::VALUE_NEGATABLE,
            'Disable deletion of object storage (S3) data, i.e. keep the storage and upload buckets untouched.',
            false
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->io = new EmberNexusStyle($input, $output);

        $this->io->title('Database Drop');

        if (!$this->isOptionActive($input, 'force')) {
            /**
             * @var QuestionHelper $helper
             */
            $helper = $this->getHelper('question');
            $question = new ConfirmationQuestion('Are you sure you want to drop all databases? [y/N]: ', false);
            if (!$helper->ask($input, $output, $question)) {
                $this->io->writeln('Aborted dropping databases.');

                return Command::FAILURE;
            }
            $this->io->newLine();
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
                $this->io->error(sprintf('Unable to drop the databases, another maintenance task holds lock:maintenance:%s (e.g. an index or type index build is running).', $lockType->value));

                return Command::FAILURE;
            }
            $locks[] = $lock;
        }

        try {
            return $this->dropAll($input);
        } finally {
            // the Redis flush removes the locks as well, releasing is then a harmless no-op
            foreach ($locks as $lock) {
                $this->maintenanceLockService->release($lock);
            }
        }
    }

    private function dropAll(InputInterface $input): int
    {
        $this->deleteCypher();

        $this->deleteMongo();

        if ($this->isOptionActive($input, 'no-files')) {
            $this->io->startSection('Task 3 of 6: Object Storage');
            $this->io->writeln('Skipping object storage deletion (--no-files).');
            $this->io->stopSection('Skipped object storage deletion.');
        } else {
            $this->deleteObjectStorage();
        }

        $this->deleteElastic();

        $this->deleteRedis();

        $this->deleteRabbitMQ();

        $this->io->finalMessage('Database successfully dropped.');

        return Command::SUCCESS;
    }

    private function deleteCypher(): void
    {
        $this->io->startSection('Task 1 of 6: Cypher');
        $this->io->writeln('Deleting Cypher data...');
        $this->cypherEntityManager->getClient()->runStatement(
            Statement::create('MATCH (n) DETACH DELETE n')
        );
        // deleting the data does not delete its indices, they would be left behind for types which never come back
        $this->indexEnsurer->dropManagedIndices();
        $this->dropSchemaIndices();
        // the type index describes the deleted data
        foreach ($this->systemBucketService->list(MphfStorageService::BUCKET_PREFIX) as $key) {
            $this->systemBucketService->delete($key);
        }
        $this->warnAboutLeftoverGraphTypes();
        $this->io->stopSection('Successfully deleted cypher data.');
    }

    /**
     * The indices of the schemas are left behind as well, they would make the next migration plans depend on old data.
     */
    private function dropSchemaIndices(): void
    {
        $client = $this->cypherEntityManager->getClient();
        $rows = $client->runStatement(Statement::create(
            'SHOW INDEXES YIELD name WHERE name STARTS WITH $prefix RETURN name',
            ['prefix' => Neo4jMigrationPlanner::INDEX_PREFIX]
        ));
        foreach ($rows as $row) {
            /** @psalm-suppress MixedAssignment */
            $name = $row->get('name');
            if (is_string($name)) {
                $client->runStatement(Statement::create(sprintf('DROP INDEX %s IF EXISTS', CypherHelper::escapeIdentifier($name))));
            }
        }
    }

    /**
     * After deleting every node, no label or relationship type is in use anymore. If Neo4j still reports some, every
     * schema sync would bring them back as schemas, which is hard to find later, so it is said here.
     */
    private function warnAboutLeftoverGraphTypes(): void
    {
        $client = $this->cypherEntityManager->getClient();
        $leftovers = [];
        foreach ([
            'nodes' => 'CALL db.labels() YIELD label RETURN label AS name',
            'relation types' => 'CALL db.relationshipTypes() YIELD relationshipType RETURN relationshipType AS name',
        ] as $kind => $query) {
            foreach ($client->runStatement(Statement::create($query)) as $row) {
                /** @psalm-suppress MixedAssignment */
                $name = $row->get('name');
                if (is_string($name)) {
                    $leftovers[] = sprintf('%s (%s)', $name, $kind);
                }
            }
        }
        if ([] !== $leftovers) {
            $this->io->warning(sprintf(
                "Neo4j still reports types after all nodes were deleted: %s.\nThe next schema sync creates schemas for them; recreate the Neo4j data volume for a really empty database.",
                implode(', ', $leftovers)
            ));
        }
    }

    private function deleteMongo(): void
    {
        $this->io->startSection('Task 2 of 6: MongoDB');
        $this->io->writeln('Deleting Mongo data...');
        $mongoDatabase = $this->mongoEntityManager->getDatabase();
        if (null !== $mongoDatabase) {
            $this->mongoEntityManager->getClient()->dropDatabase($mongoDatabase);
        }
        $this->io->stopSection('Successfully deleted Mongo data.');
    }

    private function deleteObjectStorage(): void
    {
        $this->io->startSection('Task 3 of 6: Object Storage');
        $this->io->writeln('Deleting Object data...');
        $this->deleteAllObjectsFromBucket($this->emberNexusConfiguration->getFileS3StorageBucket());
        $this->deleteAllObjectsFromBucket($this->emberNexusConfiguration->getFileS3UploadBucket());
        $this->deleteAllObjectsFromBucket($this->emberNexusConfiguration->getFileS3RenditionBucket());
        // stored responses of idempotency keys refer to the deleted data
        $this->systemBucketService->deleteByPrefix(IdempotencyResponseStore::BUCKET_PREFIX);
        $this->io->stopSection('Successfully deleted object storage.');
    }

    private function deleteAllObjectsFromBucket(string $bucket): void
    {
        $this->abortAllMultipartUploadsFromBucket($bucket);

        for ($iteration = 0; $iteration < self::MAX_S3_DELETE_ITERATIONS; ++$iteration) {
            $objects = $this->s3Client->listObjectsV2([
                'Bucket' => $bucket,
            ]);
            $objectsToBeDeleted = [];
            foreach ($objects->getContents() as $object) {
                $objectsToBeDeleted[] = [
                    'Key' => $object->getKey(),
                ];
            }
            if (0 === count($objectsToBeDeleted)) {
                return;
            }
            // S3 accepts at most 1000 keys per request
            foreach (array_chunk($objectsToBeDeleted, 1000) as $objectsChunk) {
                $result = $this->s3Client->deleteObjects([
                    'Bucket' => $bucket,
                    'Delete' => [
                        'Objects' => $objectsChunk,
                    ],
                ]);
                $errors = $result->getErrors();
                if (count($errors) > 0) {
                    $messages = [];
                    foreach ($errors as $error) {
                        $messages[] = sprintf('%s (%s)', $error->getKey() ?? '?', $error->getMessage() ?? $error->getCode() ?? 'unknown error');
                    }
                    throw new RuntimeException(sprintf("Unable to delete objects from bucket '%s': %s", $bucket, join(', ', $messages)));
                }
            }
        }

        throw new RuntimeException(sprintf("Bucket '%s' is not empty after %d delete rounds, aborting.", $bucket, self::MAX_S3_DELETE_ITERATIONS));
    }

    private function abortAllMultipartUploadsFromBucket(string $bucket): void
    {
        for ($iteration = 0; $iteration < self::MAX_S3_DELETE_ITERATIONS; ++$iteration) {
            $abortedUploads = 0;
            foreach ($this->s3Client->listMultipartUploads(['Bucket' => $bucket])->getUploads() as $upload) {
                $key = $upload->getKey();
                $uploadId = $upload->getUploadId();
                if (null === $key || null === $uploadId) {
                    continue;
                }
                $this->s3Client->abortMultipartUpload([
                    'Bucket' => $bucket,
                    'Key' => $key,
                    'UploadId' => $uploadId,
                ]);
                ++$abortedUploads;
            }
            if (0 === $abortedUploads) {
                return;
            }
        }

        throw new RuntimeException(sprintf("Unable to abort all unfinished multipart uploads of bucket '%s'.", $bucket));
    }

    private function deleteElastic(): void
    {
        $this->io->startSection('Task 4 of 6: Elastic Search');
        $this->io->writeln('Deleting Elastic data...');
        $elasticClient = ElasticsearchClientHelper::requireClient($this->elasticEntityManager->getClient());
        /**
         * @psalm-suppress PossiblyUndefinedMethod
         * @psalm-suppress InvalidArgument
         *
         * @phpstan-ignore-next-line method.notFound
         */
        $rawIndices = explode("\n", (string) $elasticClient->cat()->indices(['index' => '*'])->asString());
        $indices = [];
        foreach ($rawIndices as $rawIndex) {
            $parts = explode(' ', $rawIndex);
            if (count($parts) >= 2) {
                $indices[] = $parts[2];
            }
        }
        $indices = array_unique($indices);
        sort($indices);
        foreach ($indices as $index) {
            try {
                $elasticClient->indices()->delete(['index' => $index]);
            } catch (Throwable $t) {
                $this->io->warning(sprintf(
                    "Unable to delete Elasticsearch index '%s'.\n%s",
                    $index,
                    $t->getMessage()
                ));
            }
        }
        $this->io->stopSection('Successfully deleted Elastic data.');
    }

    private function deleteRedis(): void
    {
        $this->io->startSection('Task 5 of 6: Redis');
        $this->io->writeln('Deleting Redis data...');
        $this->redisClient->flushdb();
        // the generation was in Redis, the compiled files of the old schemas would not be named by it anymore
        $this->schemaCacheService->purge();
        $this->io->stopSection('Successfully deleted Redis data.');
    }

    private function deleteRabbitMQ(): void
    {
        $this->io->startSection('Task 6 of 6: RabbitMQ');
        $this->io->writeln('Deleting RabbitMQ data...');
        $channel = $this->amqpStreamConnection->channel();
        foreach (RabbitMQQueueType::cases() as $queue) {
            $channel->queue_delete($queue->value);
        }
        // the reminders of jobs would otherwise outlive the jobs, which are gone with Redis
        foreach ([WorkerQueueService::JOB_TIMEOUT_QUEUE, WorkerQueueService::JOB_TIMEOUT_EXPIRED_QUEUE] as $queue) {
            $channel->queue_delete($queue);
        }
        $channel->close();
        $this->io->stopSection('Successfully deleted RabbitMQ data.');
    }
}
