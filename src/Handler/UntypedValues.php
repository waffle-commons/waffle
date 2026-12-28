<?php

declare(strict_types=1);

namespace Waffle\Handler;

use Waffle\Exception\ControllerDispatchException;

/**
 * Narrows an array from an untyped source (a parameter's default value, an action's result, a parsed body) to
 * the contracts' value union at its first level: a scalar, an array, an object or null, never a resource. That
 * is the depth the handler contracts type (D-103).
 *
 * @internal stateless helper of the kernel's handlers.
 */
final class UntypedValues
{
    /**
     * @param string $source What the array is, for the error message ("The parsed body").
     *
     * @return array<array-key, string|int|float|bool|array|object|null>
     *
     * @throws ControllerDispatchException When an element is a resource, open or closed.
     */
    public static function narrow(array $values, string $source): array
    {
        $narrowed = [];
        foreach ($values as $key => $value) {
            if ($value !== null && !is_scalar($value) && !is_array($value) && !is_object($value)) {
                throw new ControllerDispatchException(sprintf(
                    '%s holds a %s at "%s", which is not a value.',
                    $source,
                    get_debug_type($value),
                    $key,
                ));
            }

            $narrowed[$key] = $value;
        }

        return $narrowed;
    }
}
