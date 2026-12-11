<?php

declare(strict_types=1);

namespace WaffleTests\Helper;

use RuntimeException;
use Waffle\Commons\Contracts\Container\Exception\NotFoundExceptionInterface;

/** What the kernel tests' container doubles throw for an id they hold no object under. */
final class MissingEntryException extends RuntimeException implements NotFoundExceptionInterface {}
