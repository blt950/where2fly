<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Website Id
    |--------------------------------------------------------------------------
    |
    | For Umami website tracking, this provides the correct website id for the current environment.
    |
    */

    'website_id_prod' => env('UMAMI_WEBSITE_ID_PROD', null),
    'website_id_efbx' => env('UMAMI_WEBSITE_ID_EFBX', null), // the efbX app, its own site in umami
    'website_id_dev' => env('UMAMI_WEBSITE_ID_DEV', null),

];
