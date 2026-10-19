<?php

declare(strict_types=1);

namespace TriCoreDb;

/**
 * When a conditional cache write is allowed to proceed.
 */
enum SetCondition: string
{
    case Always = 'Always';
    case IfAbsent = 'IfAbsent';
    case IfPresent = 'IfPresent';
}
