<?php

declare(strict_types=1);

namespace TriCoreDb;

/**
 * How a multi-query search combines its rankings.
 */
enum FusionMethod: string
{
    case Rrf = 'rrf';
    case Max = 'max';
    case Mean = 'mean';
}
