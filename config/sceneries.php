<?php

use App\Sceneries\Providers\Flightsim;
use App\Sceneries\Providers\FsAddonCompare;

return [

    /*
    |--------------------------------------------------------------------------
    | Scenery Providers
    |--------------------------------------------------------------------------
    |
    | Where sceneries come from, besides our users. When two list the same one,
    | the first in this list is shown. To remove a provider: clear its key, run
    | `cleanup:scenery-source`, and only then delete it here
    |
    */
    'providers' => [
        FsAddonCompare::class,
        Flightsim::class,
    ],

];
