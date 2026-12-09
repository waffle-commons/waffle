<?php

declare(strict_types=1);

namespace Waffle\Exception;

use Exception;
use Throwable;
use Waffle\Commons\Contracts\Exception\WaffleExceptionInterface;

/** The base of waffle's exceptions: a framework exception, under the contracts' root marker (D-102). */
class WaffleException extends Exception implements WaffleExceptionInterface
{
    /**
     * @deprecated since 0.1.0-beta8: an exception's log shape belongs to the error handler; use getMessage(),
     *             getCode() and getPrevious(); removed in 1.0.0-RC1
     *
     * @return array{
     *      message: string,
     *      code: int|string,
     *      previous: Throwable|null,
     *  }
     */
    #[\Deprecated(message: 'use getMessage(), getCode() and getPrevious()', since: '0.1.0-beta8')]
    public function serialize(): array
    {
        return [
            'message' => $this->getMessage(),
            'code' => $this->getCode(),
            'previous' => $this->getPrevious(),
        ];
    }
}
