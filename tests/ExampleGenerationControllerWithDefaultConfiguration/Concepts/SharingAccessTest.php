<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\Concepts;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;

/**
 * The requests of the guide "Sharing access and managing groups". Every step has its own users and elements in the
 * static scenario security.grantMatrix of the reference dataset (folders ), so steps do not influence each
 * other. The steps which delete a relation can only be run once per loaded dataset.
 */
class SharingAccessTest extends BaseRequestTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';
    private const string RECORDINGS = 'tests/Recordings/concepts/sharing-access/';

    private const string SHARE_ELEMENT_TOKEN = 'secret-token:QKTDyqBQrfYjKF1oTxBihQ';
    private const string SHARE_ELEMENT_RECIPIENT = '02IiNr0FNRCkxRCHEPHSxFSGU8CxUAk56rBhy';
    private const string SHARE_ELEMENT_ELEMENT = '02IiNr0FNRCl5pcUAdeEaZb8mUHjn4zaiEipV';
    private const string ADD_USER_TO_GROUP_TOKEN = 'secret-token:IeW0rLWBvJkXM30HeH2sjB';
    private const string ADD_USER_TO_GROUP_USER = '02IiNr0FNRCl5tn3DxgbY5BR25NfQsfQ6l3mK';
    private const string ADD_USER_TO_GROUP_GROUP = '02IiNr0FNRCl5tH1sttbC0lL6rDN2CsNLPlHg';
    private const string REMOVE_USER_FROM_GROUP_TOKEN = 'secret-token:WN4gZM3Ev2QU6ADS0hPF6m';
    private const string REMOVE_USER_FROM_GROUP_USER = '02IiNr0FNRCl5xQ5I0A1jZFSj3v4UZONnARRe';
    private const string REMOVE_USER_FROM_GROUP_GROUP = '02IiNr0FNRCl5wtI8WeAVdYFX2HGFuHnEvD1r';
    private const string REMOVE_USER_FROM_GROUP_MEMBERSHIP = '02IiNr0FNRCl5yxwcGCtfo2LJLPd4aufELUgn';
    private const string LEAVE_GROUP_TOKEN = 'secret-token:X6mAfP5NK6ZbgODOkf2iIm';
    private const string LEAVE_GROUP_USER = '02IiNr0FNRCl5zTWRMaxccNF5JPEdvSyNR36Y';
    private const string LEAVE_GROUP_GROUP = '02IiNr0FNRCl612c0XRRxqzDXGCabReTO2nal';
    private const string LEAVE_GROUP_MEMBERSHIP = '02IiNr0FNRCl61YZCrE71vHKVG06pUGHvkKj8';

    public function testShareElement(): void
    {
        $response = $this->runPostRequest('/', self::SHARE_ELEMENT_TOKEN, [
            'type' => 'HAS_READ_ACCESS',
            'start' => self::SHARE_ELEMENT_RECIPIENT,
            'end' => self::SHARE_ELEMENT_ELEMENT,
        ]);
        $this->assertIsCreatedResponse($response);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'share-element-response-header.txt',
            $response
        );
    }

    public function testAddUserToGroup(): void
    {
        $response = $this->runPostRequest('/', self::ADD_USER_TO_GROUP_TOKEN, [
            'type' => 'IS_IN_GROUP',
            'start' => self::ADD_USER_TO_GROUP_USER,
            'end' => self::ADD_USER_TO_GROUP_GROUP,
        ]);
        $this->assertIsCreatedResponse($response);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'add-user-to-group-response-header.txt',
            $response
        );
    }

    public function testRemoveUserFromGroup(): void
    {
        $response = $this->runDeleteRequest(sprintf('/%s', self::REMOVE_USER_FROM_GROUP_MEMBERSHIP), self::REMOVE_USER_FROM_GROUP_TOKEN);
        $this->assertIsDeletedResponse($response);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'remove-user-from-group-response-header.txt',
            $response
        );
    }

    public function testLeaveGroup(): void
    {
        $response = $this->runDeleteRequest(sprintf('/%s', self::LEAVE_GROUP_MEMBERSHIP), self::LEAVE_GROUP_TOKEN);
        $this->assertIsDeletedResponse($response);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'leave-group-response-header.txt',
            $response
        );
    }
}
