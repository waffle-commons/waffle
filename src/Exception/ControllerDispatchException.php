<?php

declare(strict_types=1);

namespace Waffle\Exception;

use RuntimeException;
use Waffle\Commons\Contracts\Exception\WaffleExceptionInterface;

/**
 * A controller cannot run for this request, or what it returned cannot become a response: a mistake in the
 * application's code or wiring, never in the request. It extends `RuntimeException`, the type the handlers threw
 * before 0.1.0-beta8 and the one their contracts name, so an existing catch keeps working.
 */
final class ControllerDispatchException extends RuntimeException implements WaffleExceptionInterface {}
