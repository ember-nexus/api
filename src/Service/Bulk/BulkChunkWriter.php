<?php

declare(strict_types=1);

namespace App\Service\Bulk;

use App\Helper\CypherRowHelper;
use Laudis\Neo4j\Contracts\TransactionInterface;
use Laudis\Neo4j\Databags\Statement;
use Laudis\Neo4j\Exception\Neo4jException;
use Psr\Log\LoggerInterface;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;
use Throwable;

/**
 * Runs the statements of a chunk of a bulk request in one Neo4j transaction. If the database rejects it, the chunk is
 * halved until the items which can't be written are isolated, so that all others are still written.
 */
class BulkChunkWriter
{
    public function __construct(
        private CypherEntityManager $cypherEntityManager,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @template T
     *
     * @param list<T>                            $items
     * @param callable(list<T>): list<Statement> $statements statements which write the given items, each returning
     *                                                       the rows `id` and `internalId` of what it wrote
     *
     * @return array{written: array<string, string>, failures: list<array{item: T, exception: Throwable}>} `written`
     *                                                                                                     maps the ids
     *                                                                                                     to internal ids
     */
    public function write(array $items, callable $statements): array
    {
        $written = [];
        $failures = [];
        $pending = [] === $items ? [] : [$items];
        while ([] !== $pending) {
            $batch = array_shift($pending);
            try {
                $written += $this->runTransaction($statements($batch));
            } catch (Throwable $exception) {
                // only an error caused by the data can be narrowed down, halving doesn't help against a broken connection
                if (count($batch) > 1 && $exception instanceof Neo4jException && 'TransientError' !== $exception->getClassification()) {
                    $half = intdiv(count($batch) + 1, 2);
                    array_unshift($pending, array_slice($batch, 0, $half), array_slice($batch, $half));
                    continue;
                }
                $this->logger->error(sprintf('Unable to write %d items of a bulk request.', count($batch)), ['exception' => $exception]);
                foreach ($batch as $item) {
                    $failures[] = ['item' => $item, 'exception' => $exception];
                }
            }
        }

        return ['written' => $written, 'failures' => $failures];
    }

    /**
     * @param list<Statement> $statements
     *
     * @return array<string, string>
     */
    private function runTransaction(array $statements): array
    {
        /** @var array<string, string> $written */
        $written = $this->cypherEntityManager->getClient()->writeTransaction(
            static function (TransactionInterface $transaction) use ($statements): array {
                $written = [];
                foreach ($statements as $statement) {
                    foreach ($transaction->runStatement($statement) as $row) {
                        $written[CypherRowHelper::requireString($row->get('id'))] = CypherRowHelper::requireString($row->get('internalId'));
                    }
                }

                return $written;
            }
        );

        return $written;
    }
}
