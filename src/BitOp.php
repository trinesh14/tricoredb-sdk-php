<?php

declare(strict_types=1);

namespace TriCoreDb;

/**
 * The bitwise operation applied across the sources. `Not` takes exactly one source.
 */
enum BitOp: string
{
    case And = 'And';
    case Or = 'Or';
    case Xor = 'Xor';
    case Not = 'Not';
}
