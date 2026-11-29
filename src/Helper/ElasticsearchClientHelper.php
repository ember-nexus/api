<?php

declare(strict_types=1);

namespace App\Helper;

use Elastic\Elasticsearch\Client;
use Elastic\Elasticsearch\ClientInterface;
use LogicException;

class ElasticsearchClientHelper
{
    /**
     * The entity manager returns the client as {@see ClientInterface}, which only offers the transport level of the
     * client. The endpoint methods like search() or indices() exist on {@see Client}, which is what the entity manager
     * is configured with.
     */
    public static function requireClient(ClientInterface $client): Client
    {
        if (!$client instanceof Client) {
            throw new LogicException(sprintf("Expected the Elasticsearch client to be an instance of '%s', got '%s'.", Client::class, get_debug_type($client)));
        }

        return $client;
    }
}
