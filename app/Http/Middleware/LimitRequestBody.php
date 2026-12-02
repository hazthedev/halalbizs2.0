<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Refuses a request body over the given byte count with 413 before the route
 * does any work (HB-G191: the public iPay88 callbacks).
 *
 * ponytail: PHP has already read the body (up to post_max_size) when this
 * runs; the hard cap on bytes taken off the wire is the web server's. This
 * only keeps oversized input away from the handler.
 */
class LimitRequestBody
{
    public function handle(Request $request, Closure $next, int $maxBytes)
    {
        // Content-Length covers multipart bodies (getContent() is empty for
        // those); getContent() covers a chunked body that sends no length.
        $size = max((int) $request->header('Content-Length'), strlen($request->getContent()));

        abort_if($size > $maxBytes, 413);

        return $next($request);
    }
}
