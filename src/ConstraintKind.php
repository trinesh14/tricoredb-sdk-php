<?php

declare(strict_types=1);

namespace TriCoreDb;

/**
 * What a graph constraint enforces.
 */
enum ConstraintKind: string
{
    case Unique = 'unique';
    case Required = 'required';
}
