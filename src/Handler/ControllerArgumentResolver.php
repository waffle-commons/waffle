<?php

declare(strict_types=1);

namespace Waffle\Handler;

use Psr\Http\Message\ServerRequestInterface;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionType;
use ReflectionUnionType;
use Waffle\Commons\Contracts\Attribute\Dto;
use Waffle\Commons\Contracts\Container\ContainerInterface;
use Waffle\Commons\Contracts\Handler\ArgumentResolverInterface;
use Waffle\Commons\Contracts\Serializer\DtoSerializerInterface;
use Waffle\Commons\Contracts\Service\ReflectionServiceInterface;
use Waffle\Commons\Utils\Exception\ValidationException;
use Waffle\Exception\ControllerDispatchException;

/**
 * Resolves a controller action's arguments, parameter by parameter, from the first
 * source that serves it: a route value (by name, coerced by
 * {@see RouteParameterCoercer}), the request, a `#[Dto]` hydrated from the body
 * ({@see DtoHydrator}), a container service, the default value, then null.
 *
 * A union-typed parameter takes the same sources over its class members, in
 * declaration order; an intersection-typed one only its default or null.
 */
final readonly class ControllerArgumentResolver implements ArgumentResolverInterface
{
    private RouteParameterCoercer $routeParameters;

    private DtoHydrator $dtoHydrator;

    /**
     * @param DtoSerializerInterface|null $serializer The serializer (API-02) that hydrates `#[Dto]` parameters when
     *                                                the application registers one; without it, the built-in
     *                                                reflection hydration serves.
     */
    public function __construct(
        private ContainerInterface $container,
        private ReflectionServiceInterface $reflectionService,
        ?DtoSerializerInterface $serializer = null,
    ) {
        $this->routeParameters = new RouteParameterCoercer();
        $this->dtoHydrator = new DtoHydrator($reflectionService, $serializer);
    }

    /**
     * @param array<string, string> $routeParams The path values of the matched route, by parameter name.
     *
     * @return list<string|int|float|bool|array<array-key, string|int|float|bool|array|object|null>|object|null>
     *
     * @throws ValidationException
     */
    #[\Override]
    public function resolve(
        object $controller,
        string $method,
        ServerRequestInterface $request,
        array $routeParams,
    ): array {
        $args = [];

        foreach ($this->reflectionService->getMethodParameters($controller, $method) as $parameter) {
            $type = $parameter->getType();
            $name = $parameter->getName();

            // A. Route parameters (by name). Validated BEFORE casting: a silent
            //    `(int) 'abc'` would normalize invalid input to 0 instead of
            //    rejecting it, unlike the DTO body-hydration path.
            if (array_key_exists($name, $routeParams)) {
                $args[] = $this->routeParameters->coerce($type, $routeParams[$name], $name);
                continue;
            }

            // B. Typed dependencies: the request, a #[Dto], a container service.
            $dependency = $this->dependency($type, $request);
            if ($dependency !== null) {
                $args[] = $dependency;
                continue;
            }

            // C. Default value.
            if ($parameter->isDefaultValueAvailable()) {
                $args[] = self::defaultValue($parameter);
                continue;
            }

            // D. Nullable.
            if ($parameter->allowsNull()) {
                $args[] = null;
                continue;
            }

            throw new ControllerDispatchException(sprintf(
                'Controller Error: Argument "$%s" in "%s::%s" cannot be resolved. Check type hints or route parameters.',
                $name,
                $controller::class,
                $method,
            ));
        }

        return $args;
    }

    /**
     * The request, a hydrated `#[Dto]` or a container service for the first class
     * member of `$type` that one of them serves, or null when none does.
     *
     * @throws ValidationException
     */
    /**
     * A parameter's default value. It is a constant expression, so a scalar, an array, an object (an enum case,
     * a `new` initializer) or null, never a resource: the checks only state it for the analyzer.
     *
     * @return string|int|float|bool|array<array-key, string|int|float|bool|array|object|null>|object|null
     */
    private static function defaultValue(ReflectionParameter $parameter): string|int|float|bool|array|object|null
    {
        $default = $parameter->getDefaultValue();
        if (!is_array($default)) {
            return $default === null || is_scalar($default) || is_object($default)
                ? $default
                : throw new ControllerDispatchException(sprintf(
                    'Default of "$%s" is a %s.',
                    $parameter->getName(),
                    get_debug_type($default),
                ));
        }

        return UntypedValues::narrow($default, sprintf('The default of "$%s"', $parameter->getName()));
    }

    private function dependency(?ReflectionType $type, ServerRequestInterface $request): ?object
    {
        $members = match (true) {
            $type instanceof ReflectionNamedType => [$type],
            $type instanceof ReflectionUnionType => $type->getTypes(),
            default => [],
        };

        foreach ($members as $member) {
            if (!$member instanceof ReflectionNamedType || $member->isBuiltin()) {
                continue;
            }

            $class = $member->getName();

            if ($class === ServerRequestInterface::class || is_subclass_of($class, ServerRequestInterface::class)) {
                return $request;
            }

            // Hydrate DTOs marked with #[Dto] from the parsed request body (RFC-011).
            if ($this->reflectionService->hasAttribute($class, Dto::class)) {
                return $this->dtoHydrator->hydrate($class, $request);
            }

            if ($this->container->has($class)) {
                return $this->container->get($class);
            }
        }

        return null;
    }
}
