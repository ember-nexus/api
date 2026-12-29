<?php

declare(strict_types=1);

namespace App\Type\Response;

use App\Type\Bulk\BulkLine;

/**
 * The `207 Multi-Status` of a bulk request: how many lines succeeded and failed, and the result of every line.
 */
class BulkResponse extends JsonResponse
{
    /**
     * @param list<BulkLine> $lines processed lines
     */
    public function __construct(array $lines)
    {
        parent::__construct(status: self::HTTP_MULTI_STATUS);
        // the lines were written already, so bytes of the request which are no UTF-8 must not fail the response
        $this->encodingOptions |= JSON_INVALID_UTF8_SUBSTITUTE;
        $failed = count(array_filter($lines, static fn (BulkLine $line): bool => $line->isFailed()));
        $this->setData([
            'type' => '_BulkResponse',
            'total' => count($lines),
            'succeeded' => count($lines) - $failed,
            'failed' => $failed,
            'results' => array_map(static fn (BulkLine $line): array => $line->toResult(), $lines),
        ]);
    }
}
