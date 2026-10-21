<?php

declare(strict_types=1);

namespace TriCoreDb;

/**
 * Index quantization of a vector collection. Stored vectors keep full precision.
 */
enum VectorQuantization: string
{
    case None = 'none';
    case Int8 = 'int8';
    /**
     * One sign bit per coordinate plus a per-vector magnitude, about 32x smaller than
     * f32, with a wider exact re-rank than Int8 gets.
     */
    case Binary = 'binary';
}
