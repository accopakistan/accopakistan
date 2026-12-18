<?php

return [

    // Only Claude (web, mobile, desktop) and Claude Code's local callback may
    // register as OAuth clients.
    'redirect_domains' => [
        'https://claude.ai',
        'https://claude.com',
        'http://localhost',
    ],

    'custom_schemes' => [],

    'allowed_origins' => [
        'https://claude.ai',
        'https://claude.com',
    ],

    'authorization_server' => null,

];
