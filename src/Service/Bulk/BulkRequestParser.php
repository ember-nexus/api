<?php

declare(strict_types=1);

namespace App\Service\Bulk;

use App\Exception\InvalidUuidException;
use App\Exception\ProblemJsonException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client400MissingPropertyExceptionFactory;
use App\Helper\JsonObjectHelper;
use App\Type\Bulk\BulkLine;
use App\Type\Bulk\BulkMethod;
use App\Type\Uuid;
use JsonException;

/**
 * Parses the NDJSON body of a bulk request. Errors of single lines are stored in the line, only a body which is empty or
 * has too many lines rejects the request.
 */
class BulkRequestParser
{
    public const int MAX_LINES = 10000;

    private const array ALLOWED_FIELDS = [
        'POST' => ['method', 'type', 'id', 'start', 'end', 'data'],
        'PUT' => ['method', 'id', 'data'],
        'PATCH' => ['method', 'id', 'data'],
        'DELETE' => ['method', 'id'],
    ];

    public function __construct(
        private BulkProblemService $bulkProblemService,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
        private Client400MissingPropertyExceptionFactory $client400MissingPropertyExceptionFactory,
    ) {
    }

    /**
     * Empty lines are ignored, the number of a line is its position in the body.
     *
     * @return list<BulkLine>
     */
    public function parse(string $body): array
    {
        $lines = [];
        /** @var array<string, int> $targets line number by element id */
        $targets = [];
        $length = strlen($body);
        for ($offset = 0, $number = 1; $offset < $length; ++$number, $offset = $end + 1) {
            $end = strpos($body, "\n", $offset);
            $end = false === $end ? $length : $end;
            $raw = substr($body, $offset, $end - $offset);
            if ('' === trim($raw)) {
                continue;
            }
            if (count($lines) >= self::MAX_LINES) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf('A bulk request can have at most %d lines.', self::MAX_LINES));
            }
            $line = new BulkLine($number, $offset, $end - $offset);
            $lines[] = $line;
            try {
                $this->parseLine($line, $raw);
            } catch (ProblemJsonException $exception) {
                $this->bulkProblemService->failLine($line, $exception);
            }
            // an invalid line targets its element as well, a later line must not act as if it had not been sent
            try {
                $this->assertTargetedOnce($line, $targets);
            } catch (ProblemJsonException $exception) {
                if (!$line->isDone()) {
                    $this->bulkProblemService->failLine($line, $exception);
                }
            }
        }
        if ([] === $lines) {
            throw $this->client400BadContentExceptionFactory->createFromDetail('A bulk request needs at least one line.');
        }

        return $lines;
    }

    /**
     * @return array<string, mixed> the object `data` of the line, which has been validated by {@see parse()}
     */
    public function getData(string $body, BulkLine $line): array
    {
        /** @psalm-suppress MixedAssignment */
        $decoded = JsonObjectHelper::decode(substr($body, $line->offset, $line->length), 2);
        /** @var array<string, mixed> $data */
        $data = is_array($decoded) ? ($decoded['data'] ?? []) : [];

        return $data;
    }

    /**
     * @param array<string, int> $targets
     */
    private function assertTargetedOnce(BulkLine $line, array &$targets): void
    {
        if (null === $line->id) {
            return;
        }
        $id = $line->id->toString();
        if (isset($targets[$id])) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("An element can only be targeted once per request, the element with id '%s' is already targeted by line %d.", $id, $targets[$id]));
        }
        $targets[$id] = $line->number;
    }

    /**
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     * @SuppressWarnings("PHPMD.NPathComplexity")
     */
    private function parseLine(BulkLine $line, string $raw): void
    {
        try {
            $content = JsonObjectHelper::decode($raw, 2);
        } catch (JsonException $exception) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf('Unable to parse line as JSON: %s.', $exception->getMessage()));
        }
        if (!is_array($content) || array_is_list($content)) {
            throw $this->client400BadContentExceptionFactory->createFromDetail('Every line has to be a JSON object.');
        }

        /** @psalm-suppress MixedAssignment */
        $rawMethod = array_key_exists('method', $content) ? $content['method'] : BulkMethod::POST->value;
        $method = is_string($rawMethod) ? BulkMethod::tryFrom($rawMethod) : null;
        if (null === $method) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate('method', 'one of POST, PUT, PATCH or DELETE', $rawMethod);
        }
        $line->method = $method;
        // an element id is read first, so that a line which is invalid otherwise still counts as targeting it
        if (array_key_exists('id', $content)) {
            $line->id = $this->getUuid($content, 'id');
        } elseif (BulkMethod::POST === $method) {
            $line->id = Uuid::generate();
        } else {
            throw $this->client400MissingPropertyExceptionFactory->createFromTemplate('id', 'uuid');
        }
        foreach (array_keys($content) as $field) {
            if (!in_array($field, self::ALLOWED_FIELDS[$method->value], true)) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("The field '%s' is not allowed in lines with the method %s.", $field, $method->value));
            }
        }

        if (array_key_exists('data', $content)) {
            $data = $content['data'];
            if (!is_array($data) || ([] !== $data && array_is_list($data))) {
                throw $this->client400BadContentExceptionFactory->createFromTemplate('data', 'object', $data);
            }
        } elseif (BulkMethod::PUT === $method || BulkMethod::PATCH === $method) {
            throw $this->client400MissingPropertyExceptionFactory->createFromTemplate('data', 'object');
        }
        if (BulkMethod::POST !== $method) {
            return;
        }
        if (!array_key_exists('type', $content)) {
            throw $this->client400MissingPropertyExceptionFactory->createFromTemplate('type', 'a valid type');
        }
        if (!is_string($content['type'])) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate('type', 'string', $content['type']);
        }
        $line->type = $content['type'];
        $line->startId = array_key_exists('start', $content) ? $this->getUuid($content, 'start') : null;
        $line->endId = array_key_exists('end', $content) ? $this->getUuid($content, 'end') : null;
    }

    /**
     * @param array<array-key, mixed> $content
     */
    private function getUuid(array $content, string $field): Uuid
    {
        $value = $content[$field];
        if (!is_string($value)) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate($field, 'uuid', $value);
        }
        try {
            return Uuid::fromString($value);
        } catch (InvalidUuidException $exception) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate($field, 'uuid', $value, $exception);
        }
    }
}
