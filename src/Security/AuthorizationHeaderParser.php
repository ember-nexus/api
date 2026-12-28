<?php

declare(strict_types=1);

namespace App\Security;

use Safe\Exceptions\UrlException;

use function count;
use function explode;
use function Safe\base64_decode;
use function str_starts_with;
use function strpos;
use function strtolower;
use function substr;

/**
 * Extracts the token of an `Authorization` header. Two schemes carry it:
 *
 * - `Bearer <token>`
 * - `Basic base64(<username>:<token>)`, for clients which can only send a username and a password (most WebDAV clients).
 *   The username is ignored, it may be empty or any other value. The password is the token, which contains a colon
 *   itself, therefore only the first colon separates the username from it (RFC 7617: a username has no colon).
 *
 * Both are only accepted for tokens in the format `secret-token:...`.
 */
class AuthorizationHeaderParser
{
    public const string TOKEN_PREFIX = 'secret-token:';

    /**
     * @return string|null the raw token, or null if the header is not a well-formed Bearer or Basic header with a token
     */
    public function extractToken(string $authorizationHeader): ?string
    {
        $parts = explode(' ', $authorizationHeader);
        if (2 !== count($parts) || '' === $parts[1]) {
            return null;
        }
        [$scheme, $credentials] = $parts;

        $token = match (strtolower($scheme)) {
            'bearer' => $credentials,
            'basic' => $this->extractPasswordFromBasicCredentials($credentials),
            default => null,
        };

        if (null === $token || !str_starts_with($token, self::TOKEN_PREFIX)) {
            return null;
        }

        return $token;
    }

    /**
     * @return string|null the credentials of a `Bearer` header whatever they are (secret token or JWT), null for other schemes
     */
    public function extractBearerCredentials(string $authorizationHeader): ?string
    {
        $parts = explode(' ', $authorizationHeader);
        if (2 !== count($parts) || '' === $parts[1] || 'bearer' !== strtolower($parts[0])) {
            return null;
        }

        return $parts[1];
    }

    private function extractPasswordFromBasicCredentials(string $base64Credentials): ?string
    {
        try {
            $credentials = base64_decode($base64Credentials, true);
        } catch (UrlException) {
            return null;
        }
        $separatorPosition = strpos($credentials, ':');
        if (false === $separatorPosition) {
            return null;
        }

        return substr($credentials, $separatorPosition + 1);
    }
}
