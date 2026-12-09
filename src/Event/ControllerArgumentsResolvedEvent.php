<?php

declare(strict_types=1);

namespace Waffle\Event;

use Psr\Http\Message\ServerRequestInterface;

final readonly class ControllerArgumentsResolvedEvent
{
    /**
     * @param list<string|int|float|bool|array<array-key, string|int|float|bool|array|object|null>|object|null> $arguments
     */
    public function __construct(
        public private(set) ServerRequestInterface $request,
        public private(set) string $controller,
        public private(set) string $method,
        public private(set) array $arguments,
    ) {}
}
