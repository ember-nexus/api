<?php

declare(strict_types=1);

namespace App\Type\WebDav;

/**
 * The three forms of a PROPFIND request body, RFC 4918 section 9.1.
 */
enum WebDavPropfindMode: string
{
    case ALL_PROPERTIES = 'allprop';
    case PROPERTY_NAMES = 'propname';
    case SELECTED_PROPERTIES = 'prop';
}
