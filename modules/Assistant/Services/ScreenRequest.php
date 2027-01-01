<?php

declare(strict_types=1);

namespace Modules\Assistant\Services;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Request as RequestFacade;
use Illuminate\Support\MessageBag;
use Illuminate\Validation\Validator;
use Modules\Assistant\Exceptions\NotReady;
use Modules\RoleAndPermission\Access\ApiAccess;
use Modules\RoleAndPermission\Access\ApiAccessRules;
use ReflectionMethod;
use RuntimeException;

/**
 * Calls the API route behind a screen, inside this process and with the login of this request. So its
 * permission middleware, validation and controller all apply, exactly as from the screen.
 *
 * An endpoint is written as "PUT leave-types/{id}".
 */
class ScreenRequest
{
    private const PREFIX = 'api/v1/';

    public function __construct(
        private readonly Application $app,
        private readonly Router $router,
        private readonly ApiAccessRules $rules,
        private readonly ApiAccess $access,
    ) {}

    /** @return list<string> any of them opens the route. Empty: the route itself asks for none. */
    public function permissions(string $endpoint): array
    {
        [$method, $path] = explode(' ', $endpoint);
        $shape = fn (string $uri) => preg_replace('/\{[^}]+\}/', '{}', $uri);
        $route = Arr::first($this->router->getRoutes()->get($method), fn (Route $route) => $shape($route->uri()) === self::PREFIX.$shape($path))
            ?? throw new RuntimeException("No route for {$endpoint}");

        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && preg_match('/permission(?:middleware)?:(.+)$/i', $middleware, $found)) {
                return explode('|', $found[1]);
            }
        }

        return [];
    }

    /**
     * Some routes decide by the record in the request, such as by the project it is in. Asked before the card,
     * so that nobody confirms what is refused after that. The route asks again when it is called.
     *
     * @param  array<string, mixed>  $params
     */
    public function mayCall(string $endpoint, array $params): bool
    {
        $request = $this->request($endpoint, $params);
        $route = $this->router->getRoutes()->match($request);
        $request->setRouteResolver(fn () => $route);

        return ! config('api_access.enforced', true) || $this->rules->hasOwnPermission($route)
            || $this->during($request, fn () => $this->access->allows($request, $this->rules->for($route) ?? ['closed']));
    }

    /**
     * What the route would refuse, without calling it.
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, string>  $labels  param => name for people
     */
    public function errors(string $endpoint, array $params, array $labels): MessageBag
    {
        $errors = new MessageBag;
        $this->validators($endpoint, $params, fn (Validator $validator) => $errors->merge($validator->addCustomAttributes($labels)->errors()));

        return $errors;
    }

    /**
     * Some screens take an id or a choice as a number only, and some as text only. The rules tell.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function typed(string $endpoint, array $params): array
    {
        $rules = [];
        $this->validators($endpoint, $params, function (Validator $validator) use (&$rules) {
            $rules += $validator->getRules();
        });
        $has = fn (string $param, string ...$names) => array_filter($names, fn (string $name) => in_array($name, $rules[$param] ?? [], true)) !== [];

        return collect($params)->map(fn ($value, string $param) => match (true) {
            is_string($value) && is_numeric($value) && $has($param, 'integer', 'int') => (int) $value,
            in_array($value, [0, 1], true) && $has($param, 'boolean', 'bool') => (bool) $value,
            is_int($value) && str_ends_with($param, '_id') && ! $has($param, 'integer', 'int') => (string) $value,
            default => $value,
        })->all();
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  Closure  $do  fn (Validator $validator): gets the one of each form that the route asks for
     */
    private function validators(string $endpoint, array $params, Closure $do): void
    {
        $request = $this->request($endpoint, $params);
        $route = $this->router->getRoutes()->match($request);

        foreach ((new ReflectionMethod($route->getControllerClass(), $route->getActionMethod()))->getParameters() as $parameter) {
            $class = $parameter->getType()?->getName();
            if ($class === null || ! is_subclass_of($class, FormRequest::class)) {
                continue;
            }

            /** @var FormRequest $form */
            $form = $class::createFrom($request, new $class);
            $form->setContainer($this->app)->setRedirector($this->app->make(Redirector::class));
            $form->setRouteResolver(fn () => $route);
            $this->during($form, function () use ($form, $do) {
                // What Laravel does before the controller, up to throwing.
                (fn () => $this->prepareForValidation())->call($form);
                $do((fn () => $this->getValidatorInstance())->call($form));
            });
        }
    }

    /**
     * @param  array<string, mixed>  $params
     *
     * @throws NotReady with the reason the screen would show
     */
    public function send(string $endpoint, array $params): void
    {
        $request = $this->request($endpoint, $this->typed($endpoint, $params));
        // Keeps an exception writable as JSON. Otherwise the reason of a refusal is lost.
        $arguments = ini_set('zend.exception_ignore_args', '1');
        try {
            $response = $this->during($request, fn () => $this->router->dispatch($request));
        } finally {
            ini_set('zend.exception_ignore_args', (string) $arguments);
        }
        $body = json_decode((string) $response->getContent(), true) ?? [];

        // Some screens answer an error with status 200.
        $isError = ($body['success'] ?? true) === false || in_array($body['status'] ?? null, ['error', 'validation_error'], true);
        if ($response->isSuccessful() && ! $isError) {
            return;
        }

        $reason = $this->reason($body);
        if (str_contains((string) $response->getContent(), 'SQLSTATE[23000]')) {
            throw new NotReady(__('assistant_records.in_use'));
        }
        // Some screens refuse with a 500. A reason in Arabic was written for people, and the rest is for our log only.
        $detail = is_string($body['error'] ?? null) ? $body['error'] : ($response->exception?->getMessage() ?: $reason);
        if ($response->getStatusCode() < 500 ? $reason !== null : preg_match('/\p{Arabic}/u', (string) $detail) && ! str_contains($detail, 'SQLSTATE')) {
            throw new NotReady($response->getStatusCode() < 500 ? $reason : $detail);
        }

        throw new RuntimeException("{$endpoint} answered {$response->getStatusCode()}: ".mb_substr((string) $detail, 0, 300));
    }

    /** @param  array<string, mixed>  $body */
    private function reason(array $body): ?string
    {
        $message = $body['message'] ?? null;
        $found = collect([
            Arr::first(Arr::flatten($body['errors'] ?? [])),
            Arr::first(Arr::flatten(array_column($message['validations'] ?? [], 'errors'))),
            is_array($message) ? ($message['description'] ?? null) : $message,
        ])->first(fn ($text) => is_string($text) && trim($text) !== '');

        // Some errors carry the query that failed.
        return $found === null || str_contains($found, 'SQLSTATE')
            ? null
            : mb_substr(__('assistant_records.reason')[trim($found)] ?? $found, 0, 400);
    }

    /** @param  array<string, mixed>  $params */
    private function request(string $endpoint, array $params): Request
    {
        [$method, $path] = explode(' ', $endpoint);
        $current = $this->app->make('request');
        $request = Request::create('/'.self::PREFIX.$path, $method, Arr::undot($params), server: [
            ...Arr::except($current->server->all(), ['CONTENT_TYPE', 'CONTENT_LENGTH', 'HTTP_CONTENT_TYPE', 'HTTP_CONTENT_LENGTH', 'QUERY_STRING']),
            'REQUEST_METHOD' => $method,
            'HTTP_ACCEPT' => 'application/json',
        ]);
        foreach (['Authorization', 'X-Tenant', 'X-Domain', 'Accept-Language', 'Lang'] as $header) {
            if ($current->headers->has($header)) {
                $request->headers->set($header, $current->headers->get($header));
            }
        }
        $request->headers->set('X-Tenant', (string) tenant('id'));

        return $request->setUserResolver($current->getUserResolver());
    }

    /** Octane keeps the application between requests, so the real request always comes back. */
    private function during(Request $request, Closure $do): mixed
    {
        $current = $this->app->make('request');
        $use = function (Request $request): void {
            $this->app->instance('request', $request);
            RequestFacade::clearResolvedInstance('request');
        };

        $use($request);
        try {
            return $do();
        } finally {
            $use($current);
        }
    }
}
