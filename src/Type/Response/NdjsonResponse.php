<?php

declare(strict_types=1);

namespace App\Type\Response;

use Symfony\Component\HttpFoundation\Response;

class NdjsonResponse extends Response
{
    public const string CONTENT_TYPE = 'application/x-ndjson';

    /**
     * @param iterable<array<string, mixed>> $lines
     */
    public function __construct(iterable $lines, int $status = self::HTTP_MULTI_STATUS)
    {
        $content = '';
        foreach ($lines as $line) {
            $content .= \Safe\json_encode($line, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)."\n";
        }
        parent::__construct($content, $status, ['Content-Type' => self::CONTENT_TYPE.'; charset=utf-8']);
    }
}
