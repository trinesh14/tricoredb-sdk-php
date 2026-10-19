<?php

declare(strict_types=1);

namespace TriCoreDb;

/**
 * What a constraint's label names.
 */
enum ConstraintTarget: string
{
    case Node = 'node';
    case Edge = 'edge';
}
