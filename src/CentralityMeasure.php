<?php

declare(strict_types=1);

namespace TriCoreDb;

/**
 * Which centrality is computed.
 */
enum CentralityMeasure: string
{
    case Betweenness = 'betweenness';
    case Closeness = 'closeness';
    case Eigenvector = 'eigenvector';
}
