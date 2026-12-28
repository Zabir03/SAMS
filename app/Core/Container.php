<?php

declare(strict_types=1);

namespace App\Core;

/**
 * A small dependency container: explicit bindings plus constructor autowiring.
 *
 * This is the seam that makes the "future infrastructure" promises real.
 * CacheInterface points at a file driver today and Redis later by changing one
 * binding — no service, controller or repository is touched.
 */
final class Container
{
    /** @var array<string,callable> */
    private array $bindings = [];

    /** @var array<string,object> */
    private array $instances = [];

    public function bind(string $abstract, callable $factory): void
    {
        $this->bindings[$abstract] = $factory;
    }

    /** Created once, reused for the rest of the request. */
    public function singleton(string $abstract, callable $factory): void
    {
        $this->bindings[$abstract] = function () use ($abstract, $factory) {
            return $this->instances[$abstract] ??= $factory($this);
        };
    }

    /** Register an already-built object — used for the request-scoped TenantContext. */
    public function instance(string $abstract, object $instance): void
    {
        $this->instances[$abstract] = $instance;
    }

    public function has(string $abstract): bool
    {
        return isset($this->bindings[$abstract]) || isset($this->instances[$abstract]);
    }

    public function get(string $abstract): mixed
    {
        if (isset($this->instances[$abstract])) {
            return $this->instances[$abstract];
        }

        if (isset($this->bindings[$abstract])) {
            return ($this->bindings[$abstract])($this);
        }

        return $this->build($abstract);
    }

    private function build(string $class): object
    {
        if (!class_exists($class)) {
            throw new \RuntimeException("Cannot resolve '{$class}' — no binding and no such class.");
        }

        $reflection = new \ReflectionClass($class);

        if (!$reflection->isInstantiable()) {
            throw new \RuntimeException("Cannot instantiate '{$class}'. Bind it explicitly.");
        }

        $constructor = $reflection->getConstructor();

        if ($constructor === null) {
            return new $class();
        }

        $arguments = [];

        foreach ($constructor->getParameters() as $parameter) {
            $type = $parameter->getType();

            if ($type instanceof \ReflectionNamedType && !$type->isBuiltin()) {
                $dependency = $type->getName();

                // An explicit binding always wins.
                if ($this->has($dependency)) {
                    $arguments[] = $this->get($dependency);
                    continue;
                }

                // An OPTIONAL dependency on an interface with no binding gets
                // its default. This matters for services that pick their own
                // implementation — TokenService chooses between the audited JWT
                // library and the built-in signer depending on what is
                // installed, and expects null here rather than a container
                // error. Without this branch, autowiring fails on a perfectly
                // valid `?TokenSignerInterface $signer = null` parameter.
                if ($parameter->isDefaultValueAvailable() && !class_exists($dependency)) {
                    $arguments[] = $parameter->getDefaultValue();
                    continue;
                }

                $arguments[] = $this->get($dependency);
                continue;
            }

            if ($parameter->isDefaultValueAvailable()) {
                $arguments[] = $parameter->getDefaultValue();
                continue;
            }

            throw new \RuntimeException(
                "Cannot resolve \${$parameter->getName()} for {$class} — no type hint and no default."
            );
        }

        return $reflection->newInstanceArgs($arguments);
    }
}
