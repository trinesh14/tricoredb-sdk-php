<?php

declare(strict_types=1);

namespace TriCoreDb;

/**
 * How two neighbour sets are scored.
 */
enum SimilarityMetric: string
{
    case Jaccard = 'jaccard';
    case Overlap = 'overlap';
}
