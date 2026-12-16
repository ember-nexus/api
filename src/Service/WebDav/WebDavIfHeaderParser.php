<?php

declare(strict_types=1);

namespace App\Service\WebDav;

use App\Type\WebDav\WebDavIfCondition;
use App\Type\WebDav\WebDavIfList;

use function Safe\preg_match;

/**
 * Parses the header `If` (RFC 4918, section 10.4): either lists, `(<token> ["etag"]) (Not <token>)`, or lists which are
 * tagged with a resource, `<url> (<token>) (…) <url> (…)`.
 */
class WebDavIfHeaderParser
{
    private const int MAX_LENGTH = 8192;
    private const int MAX_LISTS = 20;

    /**
     * One token of the header: a parenthesis, `Not`, `<…>` or `[…]`.
     */
    private const string TOKEN_PATTERN = '/\G\s*(\(|\)|Not|<[^<>\s]*>|\[(?:W\/)?"[^"]*"\])\s*/i';

    /**
     * @return list<WebDavIfList>|null null if the header is malformed
     *
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     * @SuppressWarnings("PHPMD.NPathComplexity")
     */
    public function parse(string $header): ?array
    {
        $tokens = $this->tokenize(trim($header));
        if (null === $tokens) {
            return null;
        }
        $lists = [];
        $resource = null;
        $isTagged = str_starts_with($tokens[0] ?? '', '<');
        $expectsList = false;
        $conditions = null;
        $isNegated = false;
        foreach ($tokens as $token) {
            if (null === $conditions) {
                if ('(' === $token) {
                    $conditions = [];
                    continue;
                }
                // between lists only the tag of the next resource is allowed, and every tag needs a list
                if (!$isTagged || $expectsList || !str_starts_with($token, '<')) {
                    return null;
                }
                $resource = substr($token, 1, -1);
                $expectsList = true;
                continue;
            }
            if (')' === $token) {
                if ([] === $conditions || $isNegated) {
                    return null;
                }
                $lists[] = new WebDavIfList($resource, $conditions);
                $conditions = null;
                $expectsList = false;
                continue;
            }
            if (0 === strcasecmp('Not', $token)) {
                if ($isNegated) {
                    return null;
                }
                $isNegated = true;
                continue;
            }
            if ('(' === $token) {
                return null;
            }
            $conditions[] = new WebDavIfCondition($isNegated, str_starts_with($token, '['), substr($token, 1, -1));
            $isNegated = false;
        }
        if (null !== $conditions || $expectsList || [] === $lists || count($lists) > self::MAX_LISTS) {
            return null;
        }

        return $lists;
    }

    /**
     * @return list<string>|null
     */
    private function tokenize(string $header): ?array
    {
        if ('' === $header || strlen($header) > self::MAX_LENGTH) {
            return null;
        }
        $tokens = [];
        $offset = 0;
        $length = strlen($header);
        while ($offset < $length) {
            if (1 !== preg_match(self::TOKEN_PATTERN, $header, $matches, 0, $offset) || !isset($matches[0], $matches[1])) {
                return null;
            }
            $tokens[] = $matches[1];
            $offset += strlen($matches[0]);
        }

        return $tokens;
    }
}
