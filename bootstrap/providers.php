<?php

use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    // Listed here so they load even if a deploy keeps an old package cache.
    Laravel\Passport\PassportServiceProvider::class,
    Laravel\Mcp\Server\McpServiceProvider::class,
];
