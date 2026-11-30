<?php

namespace MM\Meros\App\Middleware;

use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class AuthenticateMerosAPI {
    /**
     * Logs API request outcomes, including authentication failures and exceptions.
     *
     * @param Request $request The incoming API request.
     * @param Closure $next The next middleware.
     * @return Response
     */
    public function handle(Request $request, Closure $next): Response {
        $started = hrtime(true);
        $status = 500;

        try {
            $response = $this->authenticate($request, $next);
            $status = $response->getStatusCode();
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive');
            $response->headers->set('Cache-Control', 'private, no-store');

            return $response;
        } catch (HttpExceptionInterface $exception) {
            $status = $exception->getStatusCode();

            throw $exception;
        } finally {
            Log::channel('meros-api')->log(
                $status >= 500 ? 'error' : ($status >= 400 ? 'warning' : 'info'),
                'Meros API request.',
                [
                    'method' => $request->method(),
                    'path' => $request->getPathInfo(),
                    'status' => $status,
                    'duration_ms' => round((hrtime(true) - $started) / 1_000_000, 2),
                ]
            );
        }
    }

    /**
     * Authenticates a bearer key and attaches its configured scopes to the request.
     *
     * @param Request $request The incoming API request.
     * @param Closure $next The next middleware.
     * @return Response
     */
    private function authenticate(Request $request, Closure $next): Response {
        $key = $request->bearerToken();

        if (!is_string($key) || $key === '') {
            return response()->json(['error' => 'A valid API key is required.'], 401, ['WWW-Authenticate' => 'Bearer']);
        }

        $settings = get_option('meros_theme_settings', []);
        $keys = is_array($settings) ? ($settings['meros_api_keys'] ?? []) : [];
        $configurations = is_array($settings) ? ($settings['meros_api_keys_configuration'] ?? []) : [];

        if (!is_array($keys) || !is_array($configurations)) {
            Log::channel('meros-api')->error('Meros API key settings are invalid.');

            return response()->json(['error' => 'API authentication is unavailable.'], 500);
        }

        foreach ($configurations as $configuration) {
            if (!is_array($configuration) || !is_string($configuration['meros_api_key_label'] ?? null)) {
                continue;
            }

            $encrypted = $keys[$configuration['meros_api_key_label']] ?? null;

            if ($encrypted === null) {
                continue;
            }

            if (!is_string($encrypted) || !Crypt::appearsEncrypted($encrypted)) {
                Log::channel('meros-api')->error('Meros API key storage contains an invalid encrypted key.');

                return response()->json(['error' => 'API authentication is unavailable.'], 500);
            }

            try {
                $storedKey = Crypt::decryptString($encrypted);
            } catch (DecryptException $exception) {
                Log::channel('meros-api')->error('Meros API key decryption failed.');

                return response()->json(['error' => 'API authentication is unavailable.'], 500);
            }

            if (hash_equals($storedKey, $key)) {
                $scopes = $configuration['meros_api_key_scopes'] ?? [];

                if (!is_array($scopes)) {
                    Log::channel('meros-api')->error('Meros API key scopes are invalid.');

                    return response()->json(['error' => 'API authentication is unavailable.'], 500);
                }

                $request->attributes->set('meros_api_scopes', $scopes);
                $response = $next($request);
                $response->headers->set('Cache-Control', 'private, no-store');

                return $response;
            }
        }

        return response()->json(['error' => 'A valid API key is required.'], 401, ['WWW-Authenticate' => 'Bearer']);
    }
}