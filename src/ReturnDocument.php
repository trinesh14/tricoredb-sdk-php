<?php

declare(strict_types=1);

namespace TriCoreDb;

/**
 * Whether a by-id write hands back the document it touched, and which version of it.
 */
enum ReturnDocument: string
{
    case None = 'None';
    case Before = 'Before';
    case After = 'After';
}
