<?php

declare(strict_types=1);

namespace App\Core;

use App\Http\Middleware\MiddlewareInterface;

/**
 * Boots the application and runs the middleware pipeline.
 *
 * Kept small on purpose. The kernel of a hand-written framework is the code
 * least likely to be reviewed and most likely to hide a security bug, so there
 * is as little of it as the job allows.
 */
final class Application
{
    private Router $router;
    private Container $container;
    private Logger $logger;
    private ErrorHandler $errorHandler;

    public function __construct(private readonly string $basePath)
    {
        if (!defined('SAMS_ROOT')) {
            define('SAMS_ROOT', $this->basePath);
        }

        Env::load($this->basePath . '/.env');
        Config::load($this->basePath . '/config');

        $this->container = new Container();
        $this->router    = new Router();

        $this->container->instance(Container::class, $this->container);
        $this->container->instance(Router::class, $this->router);

        $this->container->singleton(Database::class, static fn(): Database
            => new Database(Config::get('database', [])));
    }

    public function router(): Router       { return $this->router; }
    public function container(): Container { return $this->container; }

    public function loadRoutes(string $file): void
    {
        (require $file)($this->router);
    }

    /**
     * Handle one request from start to finish.
     *
     * The Logger and ErrorHandler are built HERE rather than in the constructor
     * because the logger carries the request id, and the request id is not
     * known until the request exists.
     */
    public function handle(Request $request): Response
    {
        $this->logger = new Logger(
            $this->basePath . '/storage/logs',
            $request->requestId
        );

        $this->errorHandler = new ErrorHandler(
            $this->logger,
            (bool) Env::get('APP_DEBUG', false)
        );

        $this->container->instance(Logger::class, $this->logger);
        $this->container->instance(Request::class, $request);

        try {
            $route = $this->router->match($request);
            $request->setAttribute('route', $route['params']);

            return $this->pipeline($request, $route['middleware'], function (Request $request) use ($route): Response {
                return $this->callHandler($route['handler'], $request);
            });
        } catch (\Throwable $e) {
            // Global middleware still needs to wrap the error response, so the
            // handler output goes back through the pipeline. Without this, a
            // 500 would go out without security headers.
            $response = $this->errorHandler->handle($e, $request);

            return (new \App\Http\Middleware\SecurityHeadersMiddleware())
                ->handle($request, static fn(): Response => $response);
        }
    }

    /**
     * Run the middleware stack, innermost last.
     *
     * Built by folding the list in reverse so the FIRST middleware listed is the
     * OUTERMOST — it sees the request first and the response last. That
     * ordering is a security property, not a detail: authentication must run
     * before tenancy, tenancy before subscription, subscription before
     * permissions.
     */
    private function pipeline(Request $request, array $middleware, callable $destination): Response
    {
        $stack = array_reduce(
            array_reverse($middleware),
            function (callable $next, string $entry): callable {
                return function (Request $request) use ($next, $entry): Response {
                    /** @var MiddlewareInterface $instance */
                    $instance = $this->resolveMiddleware($entry);

                    return $instance->handle($request, $next);
                };
            },
            $destination
        );

        return $stack($request);
    }

    /**
     * Resolve a middleware entry, which may carry an argument.
     *
     *   'App\\Http\\Middleware\\TenantMiddleware'
     *   'App\\Http\\Middleware\\PermissionMiddleware:student.create'
     *   'App\\Http\\Middleware\\PermissionMiddleware:student.view|student.view.own'
     *
     * The argument is split on the LAST colon that is not part of a namespace
     * separator, so class names are unaffected — PHP namespaces use backslashes.
     *
     * Configured middleware is cloned rather than mutated, because the
     * container caches singletons: mutating one route's PermissionMiddleware
     * would silently change every other route's required permission.
     */
    private function resolveMiddleware(string $entry): MiddlewareInterface
    {
        if (!str_contains($entry, ':')) {
            return $this->container->get($entry);
        }

        [$class, $argument] = explode(':', $entry, 2);

        $instance = $this->container->get($class);

        if (!method_exists($instance, 'withArgument')) {
            throw new \LogicException(
                "{$class} was given the argument '{$argument}' but does not accept one."
            );
        }

        return $instance->withArgument($argument);
    }

    /** @param mixed $handler [ControllerClass::class, 'method'] or a closure */
    private function callHandler(mixed $handler, Request $request): Response
    {
        if (is_callable($handler)) {
            return $handler($request, $this->container);
        }

        [$class, $method] = $handler;

        $controller = $this->container->get($class);

        return $controller->$method($request);
    }

    public function errorHandler(): ErrorHandler
    {
        return $this->errorHandler ??= new ErrorHandler(
            $this->logger ??= new Logger($this->basePath . '/storage/logs'),
            (bool) Env::get('APP_DEBUG', false)
        );
    }
}
