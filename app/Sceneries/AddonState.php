<?php

namespace App\Sceneries;

enum AddonState: string
{
    case Listed = 'listed';
    // Now sold, by a provider we only take free sceneries from
    case Paid = 'paid';
    case Gone = 'gone';
    case Limited = 'limited';
    // Anything unclear, which never removes a row
    case Unknown = 'unknown';
}
