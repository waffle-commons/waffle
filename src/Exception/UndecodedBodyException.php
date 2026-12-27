<?php

declare(strict_types=1);

namespace Waffle\Exception;

/**
 * The request factory did not decode the body, so a `#[Dto]` parameter cannot be built from it. The code is the
 * HTTP status the error handler renders: the serializer answers a body past its own limits with the same two.
 */
final class UndecodedBodyException extends WaffleException
{
    /** Not valid JSON, or nested too deeply. */
    public static function malformed(): self
    {
        return new self('The request body is not valid JSON.', 400);
    }

    public static function tooLarge(): self
    {
        return new self('The request body is too large.', 413);
    }
}
