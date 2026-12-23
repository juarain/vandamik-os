<?php

declare(strict_types=1);

namespace VanDamik\StockInput\Core;

final class Router
{
    /** @var list<array{method: string, regex: string, handler: callable, options: array<string, mixed>}> */
    private array $routes = [];

    /**
     * Pattern segments: "{name}" matches one path segment, "{name:regex}" a custom one.
     *
     * @param array{auth?: bool} $options
     */
    public function add(string $method, string $pattern, callable $handler, array $options = []): void
    {
        // Custom patterns may contain quantifiers like {1,31}, so allow one level of nested braces.
        $regex = preg_replace_callback(
            '/\{([a-z_]+)(?::((?:[^{}]|\{[^{}]*\})+))?\}/',
            static fn (array $m): string => '(?P<' . $m[1] . '>' . ($m[2] ?? '[^/]+') . ')',
            $pattern
        );
        $this->routes[] = [
            'method' => strtoupper($method),
            'regex' => '#^' . $regex . '$#',
            'handler' => $handler,
            'options' => $options + ['auth' => true],
        ];
    }

    /** @return array{handler: callable, params: array<string, string>, options: array<string, mixed>} */
    public function match(string $method, string $path): array
    {
        $allowed = [];
        foreach ($this->routes as $route) {
            if (preg_match($route['regex'], $path, $m) !== 1) {
                continue;
            }
            if ($route['method'] !== $method) {
                $allowed[] = $route['method'];
                continue;
            }
            $params = array_filter($m, static fn ($key): bool => is_string($key), ARRAY_FILTER_USE_KEY);

            return ['handler' => $route['handler'], 'params' => $params, 'options' => $route['options']];
        }

        if ($allowed !== []) {
            throw new ApiException(405, 'method_not_allowed', 'Metode tidak didukung.', [], ['Allow' => implode(', ', array_unique($allowed))]);
        }

        throw ApiException::notFound('Alamat API tidak ditemukan.');
    }
}
