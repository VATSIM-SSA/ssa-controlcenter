<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * VATSSA: the local_vatssa Moodle plugin's own token (X-VATSSA-Token). No token, or one
 * shorter than 32 characters, closes the routes to everyone. Caddy also refuses the
 * path from outside: Moodle calls CC over the Docker network.
 */
class VatssaMoodleToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('vatssa.moodle.push_token');
        $given = (string) $request->header('X-VATSSA-Token');
        if (strlen($expected) < 32 || ! hash_equals($expected, $given)) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        return $next($request);
    }
}
