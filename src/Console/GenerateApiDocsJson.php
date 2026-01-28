<?php

namespace YourName\ApiDocsGenerator\Console;

use Illuminate\Console\Command;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use ReflectionMethod;

class GenerateApiDocsJson extends Command
{
    protected $signature = 'api:docs-json
        {--path=public/api-docs.json : Output file path}
        {--base-url= : Base URL to call endpoints (example http://127.0.0.1:8001)}
        {--capture-response=1 : Capture response automatically (GET only) (1/0)}
        {--timeout=15 : Request timeout seconds}

        {--auth-mode=none : none|manual|login}
        {--token= : Manual Bearer token}
        {--token-type=Bearer : Token prefix}

        {--login-url=/api/login : Login endpoint path}
        {--login-method=POST : POST/GET}
        {--login-email=docs@local.test : Login email}
        {--login-password=12345678 : Login password}
        {--token-key=token : Token key in response (token/access_token/data.token)}

        {--skip= : Skip routes contains keyword (comma separated)}';

    protected $description = 'Generate api-docs.json (routes + validation + controller params + response examples)';

    public function handle()
    {
        $capture = (int)$this->option('capture-response') === 1;
        $timeout = (int)$this->option('timeout');

        $skipKeywords = $this->option('skip')
            ? array_filter(array_map('trim', explode(',', $this->option('skip'))))
            : [];

        $token = $this->resolveToken($timeout);

        $routes = Route::getRoutes();
        $endpoints = [];

        foreach ($routes as $route) {

            if (!str_starts_with($route->uri(), 'api/')) continue;

            $action = $route->getActionName();
            if ($action === 'Closure') continue;

            if ($this->shouldSkipRoute($route->uri(), $skipKeywords)) continue;

            [$controllerClass, $controllerMethod] = $this->parseAction($action);
            if (!$controllerClass || !$controllerMethod) continue;

            $methods = $route->methods();
            $authRequired = $this->isAuthRequired($route->middleware());

            // detect group by resource
            $group = $this->detectGroup($route->uri(), $route->getName());

            // route path params + query params from controller code
            $parameters = $this->mergeParameters(
                $route->parameterNames(),
                $this->extractQueryParametersFromController($controllerClass, $controllerMethod)
            );

            $validation = $this->extractValidationRules($controllerClass, $controllerMethod);

            $endpoint = [
                'group'      => $group,
                'method'     => implode('|', $methods),
                'uri'        => '/' . $route->uri(),
                'name'       => $route->getName(),
                'action'     => $action,
                'controller' => $controllerClass,
                'handler'    => $controllerMethod,
                'middleware' => $route->middleware(),

                // swagger params
                'parameters' => $parameters,

                'auth' => [
                    'required' => $authRequired,
                ],

                'request' => [
                    'validation' => $validation,
                ],

                // response auto captured only for GET
                'response' => null,
            ];

            // Capture response ONLY for GET
            if ($capture && in_array('GET', $methods)) {
                $url = $this->buildEndpointUrl($route->uri());

                $endpoint['response'] = $this->captureResponse(
                    url: $url,
                    token: $authRequired ? $token : null,
                    timeout: $timeout
                );
            }

            $endpoints[] = $endpoint;
        }

        usort($endpoints, fn($a, $b) => strcmp($a['group'], $b['group']) ?: strcmp($a['uri'], $b['uri']));

        $data = [
            'project'      => config('app.name'),
            'base_url'     => $this->getBaseUrl(),
            'generated_at' => now()->toDateTimeString(),
            'endpoints'    => $endpoints,
        ];

        $outputPath = base_path($this->option('path'));
        if (!is_dir(dirname($outputPath))) {
            mkdir(dirname($outputPath), 0775, true);
        }

        file_put_contents(
            $outputPath,
            json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        );

        $this->info("✅ api-docs.json generated:");
        $this->line($outputPath);

        return 0;
    }

    // -------------------------
    // GROUP DETECTION
    // -------------------------
    private function detectGroup(string $uri, ?string $routeName): string
    {
        $uri = trim($uri, '/');
        $parts = explode('/', $uri);

        // api/dashboard/attachments => attachments
        if (count($parts) >= 3 && $parts[0] === 'api') {
            return $parts[2];
        }

        if ($routeName && str_contains($routeName, '.')) {
            return explode('.', $routeName)[0];
        }

        return 'general';
    }

    // -------------------------
    // TOKEN
    // -------------------------
    private function resolveToken(int $timeout): ?string
    {
        if ($this->option('token')) return $this->option('token');

        $mode = $this->option('auth-mode');

        if ($mode === 'none') return null;
        if ($mode === 'manual') return null;

        if ($mode === 'login') {
            return $this->getTokenFromLogin($timeout);
        }

        return null;
    }

    private function getTokenFromLogin(int $timeout): ?string
    {
        try {
            $base = $this->getBaseUrl();
            $loginUrl = $this->option('login-url');
            $method = strtoupper($this->option('login-method') ?: 'POST');

            $full = rtrim($base, '/') . '/' . ltrim($loginUrl, '/');

            $payload = [
                'email' => $this->option('login-email'),
                'password' => $this->option('login-password'),
            ];

            $this->info("🔐 Login request: {$full}");

            $req = Http::timeout($timeout)->acceptJson();

            $res = $method === 'GET'
                ? $req->get($full, $payload)
                : $req->post($full, $payload);

            if (!$res->successful()) {
                $this->warn("⚠️ Login failed ({$res->status()}): " . $res->body());
                return null;
            }

            $json = $res->json();
            if (!$json) return null;

            $tokenKey = $this->option('token-key') ?: 'token';
            $token = $this->arrayGetByDot($json, 'data.'.$tokenKey);

            if (!is_string($token) || $token === '') {
                $this->warn("⚠️ Token not found using token-key={$tokenKey}");
                return null;
            }

            $this->info("✅ Token received.");
            return $token;

        } catch (\Throwable $e) {
            $this->warn("⚠️ Login exception: " . $e->getMessage());
            return null;
        }
    }

    private function arrayGetByDot(array $arr, string $key)
    {
        $parts = explode('.', $key);
        $val = $arr;

        foreach ($parts as $p) {
            if (!is_array($val) || !array_key_exists($p, $val)) return null;
            $val = $val[$p];
        }

        return $val;
    }

    // -------------------------
    // ROUTE HELPERS
    // -------------------------
    private function parseAction(string $action): array
    {
        if (str_contains($action, '@')) {
            $parts = explode('@', $action);
            return [$parts[0] ?? null, $parts[1] ?? null];
        }

        if (str_contains($action, '::')) {
            $parts = explode('::', $action);
            return [$parts[0] ?? null, $parts[1] ?? null];
        }

        return [null, null];
    }

    private function shouldSkipRoute(string $uri, array $skipKeywords): bool
    {
        foreach ($skipKeywords as $kw) {
            if ($kw !== '' && str_contains($uri, $kw)) return true;
        }
        return false;
    }

    private function isAuthRequired(array $middleware): bool
    {
        foreach ($middleware as $m) {
            if ($m === 'auth' || str_starts_with($m, 'auth:')) return true;
        }
        return false;
    }

    private function mergeParameters(array $routeParams, array $queryParams): array
    {
        $params = [];

        foreach ($routeParams as $p) {
            $params[] = [
                'name' => $p,
                'in' => 'path',
                'required' => true,
                'schema' => ['type' => 'string'],
            ];
        }

        foreach ($queryParams as $qp) {
            $params[] = $qp;
        }

        return $params;
    }

    // -------------------------
    // VALIDATION
    // -------------------------
    private function extractValidationRules(string $controllerClass, string $method): array
    {
        try {
            if (!class_exists($controllerClass)) return [];

            $refMethod = new ReflectionMethod($controllerClass, $method);
            $params = $refMethod->getParameters();

            foreach ($params as $param) {
                $type = $param->getType();
                if (!$type) continue;

                $typeName = $type->getName();

                if (class_exists($typeName) && is_subclass_of($typeName, FormRequest::class)) {
                    /** @var FormRequest $request */
                    $request = app($typeName);
                    return $request->rules();
                }
            }
        } catch (\Throwable $e) {
            return [];
        }

        return [];
    }

    // -------------------------
    // CONTROLLER QUERY PARAMS
    // -------------------------
    private function extractQueryParametersFromController(string $controllerClass, string $method): array
    {
        try {
            if (!class_exists($controllerClass)) return [];

            $ref = new ReflectionMethod($controllerClass, $method);
            $file = $ref->getFileName();
            if (!$file || !file_exists($file)) return [];

            $start = $ref->getStartLine();
            $end   = $ref->getEndLine();

            $lines = file($file);
            $code  = implode("", array_slice($lines, $start - 1, $end - $start + 1));

            return $this->parseQueryParamsFromCode($code);

        } catch (\Throwable $e) {
            return [];
        }
    }

    private function parseQueryParamsFromCode(string $code): array
    {
        $params = [];

        if (preg_match_all('/\$request->([a-zA-Z_][a-zA-Z0-9_]*)/', $code, $m)) {
            foreach ($m[1] as $p) $params[] = $p;
        }

        if (preg_match_all('/\$request->(?:input|get|query)\(\s*[\'"]([^\'"]+)[\'"]\s*/', $code, $m)) {
            foreach ($m[1] as $p) $params[] = $p;
        }

        if (preg_match_all('/request\(\s*[\'"]([^\'"]+)[\'"]\s*/', $code, $m)) {
            foreach ($m[1] as $p) $params[] = $p;
        }

        $params = array_values(array_unique($params));

        $ignore = ['user', 'route', 'all', 'validated', 'header', 'headers'];
        $params = array_values(array_filter($params, fn($p) => !in_array($p, $ignore)));

        sort($params);

        return array_map(fn($p) => [
            'name' => $p,
            'in' => 'query',
            'required' => false,
            'schema' => ['type' => $this->guessType($p)],
        ], $params);
    }

    private function guessType(string $paramName): string
    {
        $paramName = strtolower($paramName);

        if (in_array($paramName, ['page', 'limit', 'per_page', 'offset', 'id'])) return 'integer';
        if (str_starts_with($paramName, 'is_') || str_ends_with($paramName, '_active')) return 'boolean';

        return 'string';
    }

    // -------------------------
    // RESPONSE CAPTURE
    // -------------------------
    private function getBaseUrl(): string
    {
        $base = $this->option('base-url') ?: config('app.url');
        return rtrim($base, '/');
    }

    private function buildEndpointUrl(string $uri): string
    {
        $base = $this->getBaseUrl();
        $uri  = ltrim($uri, '/');

        $url = $base . '/' . $uri;
        $url = preg_replace('/\{[^}]+\}/', '1', $url);

        if (!str_contains($url, '?')) {
            $url .= '?limit=10';
        }

        return $url;
    }

    private function captureResponse(string $url, ?string $token, int $timeout): array
    {
        try {
            $start = microtime(true);

            $req = Http::timeout($timeout)
                ->acceptJson()
                ->withHeaders(['X-Docs-Generator' => 'api:docs-json']);

            if ($token) {
                $tokenType = $this->option('token-type') ?: 'Bearer';
                $req = $req->withHeaders([
                    'Authorization' => $tokenType . ' ' . $token,
                ]);
            }

            $res = $req->get($url);

            $timeMs = (int)((microtime(true) - $start) * 1000);

            return [
                'url'     => $url,
                'status'  => $res->status(),
                'time_ms' => $timeMs,
                'body'    => $res->json() ?? $res->body(),
            ];
        } catch (\Throwable $e) {
            return [
                'url'    => $url,
                'status' => 0,
                'error'  => $e->getMessage(),
            ];
        }
    }
}

