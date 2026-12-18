<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The server answers on www., /public/... and /index.php/... as well. Send
 * visitors and search engines to the one real address of the page.
 */
class OneAddress
{
    public function handle(Request $request, Closure $next): Response
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);
        $www = $host && $request->getHost() === 'www.'.$host;
        $inner = in_array($request->getBaseUrl(), ['/public', '/index.php', '/public/index.php'], true);

        if (($www || $inner) && $request->isMethodSafe()) {
            $query = $request->server->get('QUERY_STRING');

            return redirect()->away(
                rtrim($www ? (string) config('app.url') : $request->getSchemeAndHttpHost(), '/')
                    .($www && ! $inner ? $request->getBaseUrl() : '')
                    .$request->getPathInfo().($query ? '?'.$query : ''),
                301,
            );
        }

        return $next($request);
    }
}
