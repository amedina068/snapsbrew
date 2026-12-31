<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses a JSON body that is not a JSON object.
 *
 * Laravel reads broken JSON as an empty body. A route then sees no fields, and
 * a route that replaces a list can remove all of it. An empty body is valid,
 * because some write routes take no fields.
 */
class RejectInvalidJson
{
    public const CODE = 'invalid_json';

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isJson() && trim($request->getContent()) !== '' && ! is_array(json_decode($request->getContent(), true))) {
            return response()->json([
                'message' => 'The request body is not a valid JSON object. Nothing was changed. Correct the JSON, then send the request again.',
                'code' => self::CODE,
            ], 400);
        }

        return $next($request);
    }
}
