<?php

declare(strict_types=1);

namespace TriCoreDb;

/**
 * Which connectivity components are grouped by.
 */
enum ComponentKind: string
{
    case Weak = 'weak';
    case Strong = 'strong';
}
