<?php

use App\Http\Middleware\EnsureLiveEditor;
use App\Mcp\Servers\AccoServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;

if (config('live-editor.enabled')) {
    Route::middleware('throttle:30,1')->group(fn () => Mcp::oauthRoutes());

    Mcp::web('/mcp', AccoServer::class)
        ->middleware(['auth:api', EnsureLiveEditor::class, 'throttle:120,1']);
}
