<?php

declare(strict_types=1);

namespace Waffle\Handler;

use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;
use Waffle\Commons\Utils\Exception\ValidationException;

/**
 * Validates and casts a route-parameter value against the controller parameter's
 * declared type, for {@see ControllerArgumentResolver}.
 *
 * Route segments arrive as raw strings. A builtin `int`, `float` or `bool` is
 * validated BEFORE casting, so an unparseable value is a field-level 422 instead of
 * a silent normalization (`(int) 'abc'` becoming `0`), the same rejection the DTO
 * body-hydration path gives. A union type keeps the raw value when `string` is one
 * of its members or none is a scalar it can coerce to; otherwise the value takes
 * the first of `int`, `float` and `bool` it fits, in that order whatever the union's:
 * PHP does not keep the order a union was written in, so `bool|int` reads `1` as the
 * integer. Every other type (untyped, a class, an intersection) receives the raw value.
 *
 * The value is whatever the router stored: `string|int|float|bool|array|object|null`
 * covers every value a router or a decoded payload can hold.
 *
 * @internal stateless collaborator of the kernel's argument resolver.
 */
final readonly class RouteParameterCoercer
{
    /** The builtin scalar types a raw route segment is coerced to, in the order a union tries them. */
    private const array COERCIBLE = ['int', 'float', 'bool'];

    /** The union member that accepts the raw segment as it is. */
    private const string RAW_MEMBER = 'string';

    /**
     * @param array<array-key, string|int|float|bool|array|object|null>|object|string|int|float|bool|null $value
     *
     * @return array<array-key, string|int|float|bool|array|object|null>|object|string|int|float|bool|null
     *
     * @throws ValidationException
     */
    public function coerce(
        ?ReflectionType $type,
        string|int|float|bool|array|object|null $value,
        string $name,
    ): string|int|float|bool|array|object|null {
        if ($type instanceof ReflectionNamedType) {
            $typeName = $type->getName();
            if (!$type->isBuiltin() || !in_array($typeName, self::COERCIBLE, true)) {
                return $value;
            }

            return $this->attempt($typeName, $value) ?? throw $this->violation($name, $typeName);
        }

        if (!$type instanceof ReflectionUnionType) {
            return $value;
        }

        $builtins = [];
        foreach ($type->getTypes() as $member) {
            if (!$member instanceof ReflectionNamedType || !$member->isBuiltin()) {
                continue;
            }

            $builtins[] = $member->getName();
        }

        $candidates = array_intersect(self::COERCIBLE, $builtins);
        if ($candidates === [] || in_array(self::RAW_MEMBER, $builtins, true)) {
            return $value;
        }

        foreach ($candidates as $candidate) {
            $coerced = $this->attempt($candidate, $value);
            if ($coerced !== null) {
                return $coerced;
            }
        }

        throw $this->violation($name, (string) $type);
    }

    /**
     * The value cast to `$typeName`, or null when it does not fit.
     *
     * @param array<array-key, string|int|float|bool|array|object|null>|object|string|int|float|bool|null $value
     */
    private function attempt(string $typeName, string|int|float|bool|array|object|null $value): int|float|bool|null
    {
        return match ($typeName) {
            'int' => $this->toInt($value),
            'float' => $this->toFloat($value),
            default => $this->toBool($value),
        };
    }

    /**
     * `FILTER_VALIDATE_INT` (not a bare digit regex + cast) so an out-of-range
     * digit string is REJECTED rather than silently aliased to
     * `PHP_INT_MAX`/`PHP_INT_MIN`.
     *
     * @param array<array-key, string|int|float|bool|array|object|null>|object|string|int|float|bool|null $value
     */
    private function toInt(string|int|float|bool|array|object|null $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (!is_string($value)) {
            return null;
        }

        $parsed = filter_var($value, FILTER_VALIDATE_INT);

        return $parsed === false ? null : $parsed;
    }

    /**
     * `is_finite()` guards against `is_numeric()`'s own blind spot: a digit
     * string with a large enough exponent (e.g. `"1e400"`) is numeric and casts
     * cleanly to `INF`, which would otherwise be silently accepted.
     *
     * @param array<array-key, string|int|float|bool|array|object|null>|object|string|int|float|bool|null $value
     */
    private function toFloat(string|int|float|bool|array|object|null $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        if (!is_string($value) || !is_numeric($value)) {
            return null;
        }

        $parsed = (float) $value;

        return is_finite($parsed) ? $parsed : null;
    }

    /**
     * Explicit bool allow-list via FILTER_NULL_ON_FAILURE: unlike a bare
     * filter_var(..., FILTER_VALIDATE_BOOLEAN), an unrecognized value is
     * distinguishable from a genuine `false` and is rejected rather than
     * silently coerced.
     *
     * @param array<array-key, string|int|float|bool|array|object|null>|object|string|int|float|bool|null $value
     */
    private function toBool(string|int|float|bool|array|object|null $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (!is_scalar($value)) {
            return null;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    }

    private function violation(string $name, string $typeName): ValidationException
    {
        return new ValidationException(
            message: sprintf('Route parameter "%s" must be of type %s.', $name, $typeName),
            field: $name,
        );
    }
}
