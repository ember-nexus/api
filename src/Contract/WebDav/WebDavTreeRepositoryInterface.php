<?php

declare(strict_types=1);

namespace App\Contract\WebDav;

use App\Type\Uuid;
use App\Type\WebDav\WebDavNode;

/**
 * Read access to the graph for the WebDAV tree. Ignores permissions on purpose: the tree is global, access is checked
 * on the elements which are actually returned.
 */
interface WebDavTreeRepositoryInterface
{
    public function getNode(Uuid $id): ?WebDavNode;

    /**
     * All children `(parent)-[:OWNS]->(child)`, including the invisible ones; the caller filters by kind.
     *
     * @param int|null $limit maximum number of rows to read, null reads all of them
     *
     * @return list<WebDavNode>
     */
    public function getChildren(Uuid $parentId, ?int $limit = null): array;

    /**
     * Children whose `name` property is one of $names, or whose id ends with one of $idTails (children without a usable
     * name are displayed by the tail of their id). Over-selects: the caller checks the display names.
     *
     * @param list<string> $names
     * @param list<string> $idTails
     *
     * @return list<WebDavNode>
     */
    public function findChildren(Uuid $parentId, array $names, array $idTails): array;
}
