<?php

declare(strict_types=1);

namespace Waffle\Exception\Container;

use Waffle\Commons\Contracts\Container\Exception\NotFoundExceptionInterface;

/**
 * @deprecated since 0.1.0-beta8: thrown by no framework code; catch
 *             Waffle\Commons\Contracts\Container\Exception\NotFoundExceptionInterface; removed in 1.0.0-RC1
 */
class NotFoundException extends ContainerException implements NotFoundExceptionInterface
{
    public function __construct(string $message = 'Service not found.', int $code = 0)
    {
        parent::__construct($message, $code);
    }
}
