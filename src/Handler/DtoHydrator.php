<?php

declare(strict_types=1);

namespace Waffle\Handler;

use InvalidArgumentException;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionType;
use ReflectionUnionType;
use Waffle\Commons\Contracts\Exception\Validation\ValidationExceptionInterface;
use Waffle\Commons\Contracts\Serializer\DtoSerializerInterface;
use Waffle\Commons\Contracts\Service\ReflectionServiceInterface;
use Waffle\Commons\Utils\Exception\ValidationException;
use Waffle\Commons\Utils\Http\RequestBodyError;
use Waffle\Exception\UndecodedBodyException;

/**
 * Hydrates a `#[Dto]`-marked controller parameter from the request body, for
 * {@see ControllerArgumentResolver}.
 *
 * With a registered serializer (API-02) that supports the class, the serializer
 * hydrates it. Otherwise the built-in reflection hydration serves: validation is
 * delegated to the DTO's Property Hooks (RFC-011 §3.1), and this class only guards
 * that the parsed body is an associative array, restricts the constructor input to
 * declared parameter names, rejects a scalar type mismatch before construction and
 * surfaces a missing required key as a ValidationException.
 *
 * A decoded body value is `string|int|float|bool|array|object|null`: every value a
 * parsed body can hold.
 *
 * @internal stateless collaborator of the kernel's argument resolver.
 */
final readonly class DtoHydrator
{
    /** The client-facing message for a plain `InvalidArgumentException` raised during construction. */
    public const string GENERIC_REJECTION = 'The payload is invalid.';

    public function __construct(
        private ReflectionServiceInterface $reflectionService,
        private ?DtoSerializerInterface $serializer = null,
    ) {}

    /**
     * @param class-string $dtoClass
     *
     * @throws ValidationException
     * @throws UndecodedBodyException When the request factory reports a body it did not decode.
     */
    public function hydrate(string $dtoClass, ServerRequestInterface $request): object
    {
        if ($this->serializer !== null && $this->serializer->supports($dtoClass)) {
            return $this->hydrateThroughSerializer($this->serializer, $dtoClass, $request);
        }

        $body = $request->getParsedBody();

        if (!is_array($body)) {
            throw match ($request->getAttribute(RequestBodyError::ATTRIBUTE)) {
                RequestBodyError::MALFORMED_JSON => UndecodedBodyException::malformed(),
                RequestBodyError::TOO_LARGE => UndecodedBodyException::tooLarge(),
                default => new ValidationException(message: sprintf('Expected JSON object body for "%s".', $dtoClass)),
            };
        }

        $body = UntypedValues::narrow($body, 'The parsed body');

        $params = $this->reflectionService->getConstructorParameters($dtoClass);

        // No constructor → no inputs to hydrate; the DTO is its own default.
        if ($params === null) {
            return $this->reflectionService->newInstance($dtoClass);
        }

        $args = [];
        foreach ($params as $param) {
            $paramName = $param->getName();

            if (array_key_exists($paramName, $body)) {
                $this->assertAssignable($param, $body[$paramName], $dtoClass);
                $args[$paramName] = $body[$paramName];
                continue;
            }

            if ($param->isDefaultValueAvailable()) {
                continue; // omit — PHP fills in default at call time.
            }

            if ($param->allowsNull()) {
                $args[$paramName] = null;
                continue;
            }

            throw new ValidationException(
                message: sprintf('Missing required field "%s" for "%s".', $paramName, $dtoClass),
                field: $paramName,
            );
        }

        // Value-level validation lives inside the DTO's Property Hooks (RFC-011).
        // Scalar *type* mismatches were already rejected by assertAssignable() above,
        // so a native \TypeError can no longer reach this point — the framework never
        // catches Error subclasses. Translate hook-driven rejections into a unified
        // ValidationException for the RFC 7807 422 mapping.
        try {
            return $this->reflectionService->newInstance($dtoClass, $args);
        } catch (ValidationExceptionInterface $e) {
            // DTO emitted a typed validation error — preserve `field` + bubble.
            throw $e;
        } catch (InvalidArgumentException $e) {
            // A Property Hook rejected the value with a plain \InvalidArgumentException
            // (the DTO author opted out of typed reporting). Unify it as a 422. Only a
            // ValidationExceptionInterface speaks to the client: a plain exception may
            // come from any code the constructor calls, so the 422 gets the serializer
            // path's generic message and the original stays `previous` for the log.
            throw new ValidationException(message: self::GENERIC_REJECTION, field: null, previous: $e);
        }
    }

    /**
     * Hydrates a `#[Dto]` through the serializer (API-02): from the parsed body
     * when the request factory parsed one (a POST), otherwise from the raw body,
     * decoded within the serializer's size and depth limits — which covers PUT
     * and PATCH, whose bodies the request factory leaves unparsed, and a POST body
     * past the factory's own limits. A payload that
     * does not fit the DTO is a 422 naming the field; a malformed or oversized
     * one carries its own status (400, 413).
     *
     * @param class-string $dtoClass
     */
    private function hydrateThroughSerializer(
        DtoSerializerInterface $serializer,
        string $dtoClass,
        ServerRequestInterface $request,
    ): object {
        $body = $request->getParsedBody();

        return is_array($body)
            ? $serializer->denormalize($body, $dtoClass)
            : $serializer->deserialize((string) $request->getBody(), $dtoClass);
    }

    /**
     * Rejects a body value whose runtime type cannot satisfy the parameter's
     * declared type BEFORE construction. A scalar mismatch (e.g. "thirty" for
     * `int $age`) becomes a field-level 422 here instead of relying on catching
     * PHP's native \TypeError — an Error subclass the framework must let
     * propagate, never intercept. Only the value's own type matters, so an array's elements are not typed here.
     *
     * @throws ValidationException
     */
    private function assertAssignable(
        ReflectionParameter $param,
        string|int|float|bool|array|object|null $value,
        string $dtoClass,
    ): void {
        $type = $param->getType();

        // Untyped, or an intersection type we cannot satisfy from a JSON scalar:
        // defer to the constructor / Property Hook.
        if (!$type instanceof ReflectionNamedType && !$type instanceof ReflectionUnionType) {
            return;
        }

        if ($value === null) {
            if (!$type->allowsNull()) {
                throw $this->typeViolation($param, $type, $dtoClass);
            }
            return;
        }

        $candidates = $type instanceof ReflectionNamedType ? [$type] : $type->getTypes();
        foreach ($candidates as $candidate) {
            if ($candidate instanceof ReflectionNamedType && $this->valueSatisfies($value, $candidate->getName())) {
                return;
            }
        }

        throw $this->typeViolation($param, $type, $dtoClass);
    }

    /**
     * Whether a decoded JSON value can satisfy a declared scalar/array type.
     * Object and class/interface types resolve to `false`: this hydrator fills
     * scalars and arrays from the request body, not nested objects. Only the value's own type matters.
     */
    private function valueSatisfies(string|int|float|bool|array|object $value, string $typeName): bool
    {
        return match ($typeName) {
            'mixed' => true,
            'int' => is_int($value),
            'float' => is_int($value) || is_float($value),
            'string' => is_string($value),
            'bool' => is_bool($value),
            'array', 'iterable' => is_array($value),
            default => false,
        };
    }

    private function typeViolation(
        ReflectionParameter $param,
        ReflectionType $type,
        string $dtoClass,
    ): ValidationException {
        return new ValidationException(
            message: sprintf('Field "%s" must be of type %s for "%s".', $param->getName(), (string) $type, $dtoClass),
            field: $param->getName(),
        );
    }
}
