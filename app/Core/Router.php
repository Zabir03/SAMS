<?php

declare(strict_types=1);

namespace App\Core;

use App\Exceptions\MethodNotAllowedException;
use App\Exceptions\NotFoundException;

/**
 * Route registration and dispatch.
 *
 * Routes are declared in routes/api.php as data, which means the full route
 * table can be printed, diffed in a pull request, and — importantly — AUDITED.
 * "Show me every endpoint that does not require authentication" is a grep, not
 * an archaeology project.
 */
final class Router
{
    /** @var array<string,array<array{pattern:string,params:array,handler:mixed,middleware:array,name:?string}>> */
    private array $routes = [];

    /** @var array<string> Middleware applied to the group currently being defined. */
    private array $groupMiddleware = [];
    private string $groupPrefix = '';

    public function get(string $path, mixed $handler): self    { return $this->add('GET', $path, $handler); }
    public function post(string $path, mixed $handler): self   { return $this->add('POST', $path, $handler); }
    public function put(string $path, mixed $handler): self    { return $this->add('PUT', $path, $handler); }
    public function patch(string $path, mixed $handler): self  { return $this->add('PATCH', $path, $handler); }
    public function delete(string $path, mixed $handler): self { return $this->add('DELETE', $path, $handler); }

    /**
     * Define a group of routes sharing a prefix and middleware stack.
     *
     * Middleware is declared per group rather than per route so that a new
     * endpoint added inside an authenticated group is authenticated by default.
     * The failure mode of the opposite arrangement — forgetting to add auth to
     * one new route — is a public endpoint nobody notices.
     */
    public function group(array $options, callable $definition): void
    {
        $previousPrefix     = $this->groupPrefix;
        $previousMiddleware = $this->groupMiddleware;

        $this->groupPrefix    .= $options['prefix'] ?? '';
        $this->groupMiddleware = array_merge($this->groupMiddleware, $options['middleware'] ?? []);

        $definition($this);

        $this->groupPrefix     = $previousPrefix;
        $this->groupMiddleware = $previousMiddleware;
    }

    private function add(string $method, string $path, mixed $handler): self
    {
        $full = '/' . trim($this->groupPrefix . $path, '/');

        // {uid} becomes a named capture group. The character class excludes '/'
        // so a path parameter can never swallow the rest of the URL.
        $pattern = preg_replace('#\{(\w+)\}#', '(?P<$1>[^/]+)', $full);

        $this->routes[$method][] = [
            'pattern'    => '#^' . $pattern . '$#',
            'path'       => $full,
            'handler'    => $handler,
            'middleware' => $this->groupMiddleware,
            'name'       => null,
        ];

        return $this;
    }

    /**
     * Match a request to a route.
     *
     * @return array{handler:mixed,middleware:array,params:array}
     * @throws NotFoundException
     */
    public function match(Request $request): array
    {
        foreach ($this->routes[$request->method] ?? [] as $route) {
            if (preg_match($route['pattern'], $request->path, $matches)) {
                $params = array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY);

                return [
                    'handler'    => $route['handler'],
                    'middleware' => $route['middleware'],
                    'params'     => $params,
                ];
            }
        }

        // A path that exists under a different verb gets 405, not 404 — that is
        // a genuine client bug worth reporting accurately, and it leaks nothing
        // because the path was already known to the caller.
        foreach ($this->routes as $method => $routes) {
            if ($method === $request->method) {
                continue;
            }
            foreach ($routes as $route) {
                if (preg_match($route['pattern'], $request->path)) {
                    throw (new MethodNotAllowedException(
                        "Method {$request->method} is not allowed for this endpoint. Allowed: {$method}."
                    ))->withContext(['allowed' => $method]);
                }
            }
        }

        throw new NotFoundException('Endpoint not found.');
    }

    /** The full route table, for auditing and documentation. */
    public function table(): array
    {
        $rows = [];

        foreach ($this->routes as $method => $routes) {
            foreach ($routes as $route) {
                $rows[] = [
                    'method'     => $method,
                    'path'       => $route['path'],
                    'middleware' => $route['middleware'],
                ];
            }
        }

        usort($rows, static fn(array $a, array $b): int => $a['path'] <=> $b['path']);

        return $rows;
    }
}
