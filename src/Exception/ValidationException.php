<?php

declare(strict_types=1);

namespace Waffle\Exception;

use Throwable;
use Waffle\Commons\Contracts\Exception\Validation\ValidationExceptionInterface;

/**
 * Thrown when DTO hydration fails (missing required key, wrong shape) or when a
 * PHP 8.5 Property Hook rejects an input value inside a `#[Dto]`-marked class.
 *
 * The default code (422) is the HTTP status the JsonErrorRenderer will emit
 * via the RFC 7807 mapping; the renderer also surfaces `field` in the payload
 * when present.
 *
 * @deprecated since 0.1.0-beta8: waffle's copy of the framework's validation failure; use
 *             Waffle\Commons\Utils\Exception\ValidationException, and catch
 *             Contracts\Exception\Validation\ValidationExceptionInterface; removed in 1.0.0-RC1
 */
class ValidationException extends WaffleException implements ValidationExceptionInterface
{
    public function __construct(
        string $message,
        private(set) ?string $field = null,
        int $code = 422,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    #[\Override]
    public function getField(): ?string
    {
        return $this->field;
    }
}
