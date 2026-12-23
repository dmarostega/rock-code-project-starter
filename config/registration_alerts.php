<?php

return [
    'enabled' => (bool) env('REGISTRATION_ALERTS_ENABLED', false),
    'recipient' => env('REGISTRATION_ALERTS_RECIPIENT'),
];
