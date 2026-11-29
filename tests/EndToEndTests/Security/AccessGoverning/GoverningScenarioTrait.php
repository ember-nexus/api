<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Security\AccessGoverning;

use App\Tests\EndToEndTests\Security\AuditFindings\AuditHelperTrait;

/**
 * Builds the small graphs of the access governing tests. Every test registers its own users, so the tests do not
 * depend on each other or on the reference dataset, and can be repeated on the same database.
 *
 * - the owner creates the document and owns it
 * - the giver is the user who tries to hand out access to the document, they hold the given accesses on it
 * - the recipient is another user, who is supposed to receive access; the giver can read the user node but has no other
 *   access to it, as this is what a user who shares something with someone else usually has
 *
 * @mixin \App\Tests\EndToEndTests\BaseRequestTestCase
 */
trait GoverningScenarioTrait
{
    use AuditHelperTrait;

    /**
     * @param list<string|array{0: string, 1: array<string, mixed>}> $giverAccess names of the accesses the giver holds on
     *                                                                            the document, as `READ` or as `['GOVERN', ['onLabel' => 'Data']]` for a conditional one
     *
     * @return array{owner: array{id: string, email: string, token: string}, giver: array{id: string, email: string, token: string}, recipient: array{id: string, email: string, token: string}, document: string}
     */
    private function scenario(array $giverAccess, bool $giverCanReadRecipient = true): array
    {
        $owner = $this->registerUser('govern-owner');
        $giver = $this->registerUser('govern-giver');
        $recipient = $this->registerUser('govern-recipient');
        $document = $this->createNodeAs($owner['token'], 'Data', 'document of the owner');
        foreach ($giverAccess as $access) {
            [$name, $conditions] = is_array($access) ? $access : [$access, []];
            $this->grantInGraph(sprintf('HAS_%s_ACCESS', $name), $giver['id'], $document, $conditions);
        }
        if ($giverCanReadRecipient) {
            $this->grantInGraph('HAS_READ_ACCESS', $giver['id'], $recipient['id']);
        }

        return ['owner' => $owner, 'giver' => $giver, 'recipient' => $recipient, 'document' => $document];
    }

    /**
     * @return array<string, array{string}>
     */
    private static function everyAccessName(): array
    {
        return [
            'READ' => ['READ'],
            'CREATE' => ['CREATE'],
            'UPDATE' => ['UPDATE'],
            'DELETE' => ['DELETE'],
            'SEARCH' => ['SEARCH'],
            'GOVERN' => ['GOVERN'],
            'EXECUTE' => ['EXECUTE'],
        ];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function postAs(string $token, array $body): int
    {
        return $this->runPostRequest('/', $token, $body)->getStatusCode();
    }
}
