<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureLiveEditor
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        abort_unless(
            $user && $user->is_active && $user->can('live_editor.use') && $user->tokenCan('mcp:use'),
            403,
            'This account is not allowed to edit the live site through Claude.'
        );

        return $next($request);
    }
}
