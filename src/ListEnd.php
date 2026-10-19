<?php

declare(strict_types=1);

namespace TriCoreDb;

/**
 * Which end of a list an element leaves or joins.
 */
enum ListEnd: string
{
    case Left = 'Left';
    case Right = 'Right';
}
