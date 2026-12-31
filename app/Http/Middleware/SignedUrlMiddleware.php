<?php

namespace App\Http\Middleware;

use App\Models\ApiLog;
use App\Models\Snap;
use App\Models\Template;
use App\Models\User;
use App\Support\SignedUrlKeys;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

class SignedUrlMiddleware
{
    /** The start of the snap cache key. Never change it: see cacheUrl(). */
    private const CACHE_URL = 'https://snapsbrew.com/signed-url/image.jpg';

    private const SIGNED_PARAMETERS = ['format', 'template_id', 'transparent', 'variants'];

    /**
     * The parameters that this middleware sets on the request. The signature
     * leaves them out, so a client must never send them.
     */
    private const RESERVED_PARAMETERS = ['identifier', 'api_log_uuid'];

    /**
     * Handle an incoming request.
     *
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        // The cache key hashes the query. A reserved parameter is not signed,
        // so a new value on each request missed the cache and forced a new
        // render. With the reserved parameters refused, every parameter in the
        // query is signed. A normal URL keeps the key it always had.
        foreach (array_keys($request->all()) as $name) {
            if (in_array(strtolower((string) $name), self::RESERVED_PARAMETERS, true)) {
                abort(400, 'The signed URL has a reserved parameter.');
            }
        }

        // Only the query is signed. `$request->input()` also reads a JSON body,
        // which can carry signed fields that are not in the URL.
        $query = $this->signedQuery($request);
        $template = $query === null ? null : $this->getTemplate($query['template_id'] ?? '');

        // A deactivated owner of the template gets no render and no cached
        // image, the same as a template that does not exist.
        if (! $template || $this->ownerIsDeactivated($template)) {
            return response()->file(public_path('/images/default-img.png'));
        }

        // Fold the published version into the cache key (F8) so publishing a new
        // version busts the md5(fullUrl) dedup and stops serving a retracted
        // render. Missing version ⇒ empty suffix (back-compat for unpublished).
        $identifier = md5($this->cacheUrl($query).'|v='.($template->published_version_id ?? ''));

        // A cached snap is served before the signature check. The cache key
        // hashes the query with its signature, and only a URL with a valid
        // signature renders a snap. So a hit is a URL that a valid key signed.
        // A revoked key keeps the images that it already rendered, but it
        // cannot render a new image.
        $snap = $this->getSnap($identifier);

        if ($snap) {
            return redirect($snap->imageUrl);
        }

        $apiKey = $this->resolveApiKey($query, $template);

        if (! $apiKey) {
            return response()->file(public_path('/images/default-img.png'));
        }

        // The usage log names the user whose key signed the URL.
        $apiLog = ApiLog::create([
            'request' => json_encode($query),
            'user_id' => $apiKey['user_id'],
            'url' => $request->fullUrl(),
            'method' => $request->method(),
            'ip_address' => $request->ip(),
            'personal_access_token_id' => $apiKey['token_id'],
            'type' => 'signed_url',
        ]);

        $request->attributes->add([
            'api_log' => $apiLog,
            'identifier' => $identifier,
            'template' => $template,
        ]);

        return $next($request);
    }

    /**
     * The parameters of the query, or null when they are not a flat list.
     *
     * The signature covers `name=value` pairs that `&` joins, with no escape.
     * So a name with `=` or `&`, or a value that holds another parameter, can
     * give the same signature to a different request.
     *
     * @return array<string, string>|null
     */
    private function signedQuery(Request $request): ?array
    {
        $query = [];

        foreach ($request->query->all() as $name => $value) {
            if (is_array($value) || strpbrk((string) $name, '=&') !== false) {
                return null;
            }

            foreach (self::SIGNED_PARAMETERS as $parameter) {
                if (str_contains((string) $value, "&{$parameter}=")) {
                    return null;
                }
            }

            $query[$name] = (string) $value;
        }

        return $query;
    }

    /**
     * The URL that the snap cache key hashes. It comes from the parameters and
     * not from the text of the request, because one signed URL has many
     * spellings: an encoded letter in the path, or a space that the app trims.
     *
     * It keeps the origin that every existing snap was cached under, so the
     * key does not depend on the host that serves the request. Another key
     * misses the cache, and each image renders again.
     *
     * @param  array<string, string>  $query
     */
    private function cacheUrl(array $query): string
    {
        ksort($query);

        return self::CACHE_URL.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @param  array<string, string>  $query
     * @return array{id: int, token_id: int, user_id: int}|null
     */
    private function resolveApiKey(array $query, Template $template): ?array
    {
        $signature = $query['signature'] ?? '';

        if ($signature === '') {
            return null;
        }

        $fields = Arr::except($query, 'signature');

        $fields = collect($fields)
            ->sortKeys()
            ->map(function ($value, $key) {
                return "{$key}={$value}";
            })
            ->toArray();

        $fields = implode('&', $fields);

        // A template with no company has no keys. No signup path writes one.
        if ($template->company_id === null) {
            return null;
        }

        return SignedUrlKeys::match($template->company_id, $fields, $signature);
    }

    /**
     * Only a snap with a stored image is a cache hit. A row with no image is
     * the remains of a failed render, and a redirect to its empty image URL
     * sends the visitor to the home page. The request renders again instead.
     */
    private function getSnap($identifier)
    {
        return Snap::where('identifier', $identifier)->withImage()->latest('id')->first();
    }

    private function ownerIsDeactivated(Template $template): bool
    {
        return User::query()
            ->whereKey($template->user_id)
            ->whereNotNull('deactivated_at')
            ->exists();
    }

    private function getTemplate($templateId): ?Template
    {
        return Template::uuid($templateId)->first();
    }
}
