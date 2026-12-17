<?php

declare(strict_types=1);

namespace App\Service\Lock;

use App\Type\Lock\ElementLock;
use Symfony\Component\HttpFoundation\Request;

use function Safe\preg_match;
use function Safe\preg_match_all;

/**
 * Reads the lock tokens which a request submits.
 */
class LockTokenService
{
    /**
     * A request never needs more than a handful of tokens: one per locked element it changes.
     */
    public const int MAX_SUBMITTED_TOKENS = 10;

    private const string TOKEN_PATTERN = '[0-9A-Za-z-]{8,64}';

    /**
     * The tokens of the `If` header (RFC 4918, section 10.4.1): every lock token in it is submitted, also one in a `Not`
     * condition. Whether the header is true as a condition is decided by WebDavIfHeaderEvaluator.
     *
     * @return list<string>
     *
     * @psalm-suppress PossiblyNullArgument, PossiblyNullArrayAccess, MixedArgument
     */
    public function getSubmittedTokens(Request $request): array
    {
        $header = implode(' ', $request->headers->all('If'));
        if ('' === $header || strlen($header) > 8192) {
            return [];
        }
        preg_match_all('/<'.preg_quote(ElementLock::TOKEN_PREFIX, '/').'('.self::TOKEN_PATTERN.')>/', $header, $matches);

        return array_values(array_unique(array_map(static fn (string $value): string => ElementLock::TOKEN_PREFIX.$value, $matches[1])));
    }

    /**
     * The token of the `Lock-Token` header of `UNLOCK` (RFC 4918, section 10.5), `<opaquelocktoken:…>`.
     */
    public function getLockTokenHeader(Request $request): ?string
    {
        $header = trim((string) $request->headers->get('Lock-Token'));
        if (1 !== preg_match('/^<'.preg_quote(ElementLock::TOKEN_PREFIX, '/').'('.self::TOKEN_PATTERN.')>$/', $header, $matches) || !isset($matches[1])) {
            return null;
        }

        return ElementLock::TOKEN_PREFIX.$matches[1];
    }

    /**
     * The seconds of the `Timeout` header (RFC 4918, section 10.7): the first `Second-<n>` entry, `Infinite` and a
     * missing header ask for the longest possible timeout.
     */
    public function getRequestedTimeout(Request $request): int
    {
        $header = (string) $request->headers->get('Timeout');
        /** @psalm-suppress RedundantCondition */
        if (1 === preg_match('/Second-(\d{1,9})/i', $header, $matches) && isset($matches[1])) {
            return (int) $matches[1];
        }

        return ElementLockService::DEFAULT_TIMEOUT_IN_SECONDS;
    }
}
