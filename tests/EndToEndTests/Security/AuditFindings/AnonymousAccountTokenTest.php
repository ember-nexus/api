<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Security\AuditFindings;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use Throwable;

/**
 * Audit finding "POST /token does not refuse the anonymous account": the account is the identity of everybody without
 * a token, it is not meant to be logged in to. A token for it is marked as non-anonymous, which bypasses
 * `ANONYMOUS_USER_READONLY`.
 */
class AnonymousAccountTokenTest extends BaseRequestTestCase
{
    use AuditHelperTrait;

    private const string ANONYMOUS_USER_ID = '02IiNr0GOoKiPMLSxpKrArvUWmaEqZ5h7Uybr';

    public function testNoTokenCanBeCreatedForTheAnonymousAccount(): void
    {
        $client = $this->getCypherClient();
        $row = $client->run('MATCH (u:User {id: $id}) RETURN u.email AS email, u._passwordHash AS hash', ['id' => self::ANONYMOUS_USER_ID])->first();
        $email = $row->get('email');
        $originalHash = $row->get('hash');
        $this->assertIsString($email, 'precondition: the anonymous account has an e-mail address');
        $client->run('MATCH (u:User {id: $id}) SET u._passwordHash = $hash', ['id' => self::ANONYMOUS_USER_ID, 'hash' => password_hash('1234', PASSWORD_ARGON2ID)]);

        try {
            $response = $this->runPostRequest('/token', null, ['type' => 'Token', 'uniqueUserIdentifier' => $email, 'password' => '1234']);
            $this->assertSame(403, $response->getStatusCode(), 'a token for the anonymous account was created');
        } finally {
            try {
                $client->run('MATCH (u:User {id: $id}) SET u._passwordHash = $hash', ['id' => self::ANONYMOUS_USER_ID, 'hash' => $originalHash]);
            } catch (Throwable) {
            }
        }
    }
}
