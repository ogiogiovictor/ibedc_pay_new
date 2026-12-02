<?php

return [

    /*
    |--------------------------------------------------------------------------
    | API documentation access
    |--------------------------------------------------------------------------
    |
    | Only signed-in admin users whose email is in this list can open the
    | developer API documentation page (/api-docs). Comparison is
    | case-insensitive. Override with API_DOCS_ALLOWED_EMAILS in .env as a
    | comma-separated list.
    |
    */

    'allowed_emails' => array_values(array_filter(array_map(
        fn ($email) => strtolower(trim($email)),
        explode(',', env('API_DOCS_ALLOWED_EMAILS', 'victor.ogiogio@ibedc.com,tolulope.oladejo@ibedc.com'))
    ))),

];
