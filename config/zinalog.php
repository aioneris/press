<?php

/*
| Error logging to a Zinalog server (App\Monitoring\Zinalog). The address,
| key, name and level come from Site Settings › Logging, applied over
| these defaults by ZinalogSettings. Only the delivery limits are set here.
*/

return [

    'enabled' => false,
    'url' => '',
    'api_key' => '',
    'service' => '',

    // The least severe level sent: error, warning or info.
    'level' => 'error',

    // Seconds for a whole request; connecting gets at most one of them.
    'timeout' => 2,

    // Extra tries after a network failure or a 5xx answer.
    'retries' => 1,

    // How long sending stops after a failure that would only repeat.
    'pause_seconds' => [
        'unreachable' => 60,
        'unauthorised' => 600,
        'rate_limited' => 60,
    ],

    // Where pauses are shared between processes: a local store, so error
    // reporting does not depend on the database.
    'pause_store' => 'file',

    // Different events one web request may send; repeats are counted instead.
    'buffer_limit' => 25,

];
