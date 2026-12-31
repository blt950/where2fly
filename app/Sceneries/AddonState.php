<?php

namespace App\Sceneries;

enum AddonState: string
{
    case Listed = 'listed';
    // Now sold, by a provider we only take free sceneries from
    case Paid = 'paid';
    case Gone = 'gone';
    // Still there, but something we don't list
    case Excluded = 'excluded';
    case Limited = 'limited';
    // Anything unclear, which never removes a row
    case Unknown = 'unknown';
}
