<?php declare(strict_types=1);

namespace App\Core;

/**
 * Routing.
 *
 * Patterns use {name} for a path segment. Routes are matched in the order they
 * are declared, so a literal like /orders/queue must be registered before
 * /orders/{id} or the literal is swallowed by the parameter.
 */
final class Router
{
    /** @var array<int,array{method:string,pattern:string,handler:callable,roles:array}> */
    private array $routes = [];

    public function get(string $pattern, callable $handler, array $roles = []): void
    {
        $this->add('GET', $pattern, $handler, $roles);
    }

    public function post(string $pattern, callable $handler, array $roles = []): void
    {
        $this->add('POST', $pattern, $handler, $roles);
    }

    public function patch(string $pattern, callable $handler, array $roles = []): void
    {
        $this->add('PATCH', $pattern, $handler, $roles);
    }

    public function delete(string $pattern, callable $handler, array $roles = []): void
    {
        $this->add('DELETE', $pattern, $handler, $roles);
    }

    private function add(string $method, string $pattern, callable $handler, array $roles): void
    {
        $this->routes[] = compact('method', 'pattern', 'handler', 'roles');
    }

    /** @return array{handler:callable,params:array,roles:array}|null */
    public function match(string $method, string $path): ?array
    {
        $pathMatched = false;

        foreach ($this->routes as $route) {
            $regex = '#^' . preg_replace('/\{([a-zA-Z_]+)\}/', '(?P<$1>[^/]+)', $route['pattern']) . '$#';

            if (preg_match($regex, $path, $matches) !== 1) {
                continue;
            }

            $pathMatched = true;

            if ($route['method'] !== $method) {
                continue;
            }

            $params = array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY);

            return ['handler' => $route['handler'], 'params' => $params, 'roles' => $route['roles']];
        }

        // A known path with the wrong verb is 405, not 404 — the distinction
        // tells a client it has the right URL and the wrong method.
        if ($pathMatched) {
            throw new HttpException('METHOD_NOT_ALLOWED', 'That method is not allowed here.', 405);
        }

        return null;
    }
}
