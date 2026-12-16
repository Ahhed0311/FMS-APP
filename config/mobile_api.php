<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Mobile app sign-in
    |--------------------------------------------------------------------------
    |
    | How many days a phone stays signed in to the FMS mobile app before it has
    | to sign in again. 0 keeps it signed in until the user signs out.
    |
    */

    'token_lifetime_days' => (int) env('MOBILE_API_TOKEN_DAYS', 60),

];
