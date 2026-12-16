<?php

declare(strict_types=1);

namespace App\Type\WebDav;

enum WebDavMoveMode
{
    /** the element gets a new parent and/or name */
    case MOVE;
    /** the destination folder owns the element already, only the source folder stops owning it */
    case UNLINK;
    /** a file replaces a file and takes over its relations */
    case TAKEOVER;
    /** a file replaces the binary of an implicit file */
    case BINARY;
}
