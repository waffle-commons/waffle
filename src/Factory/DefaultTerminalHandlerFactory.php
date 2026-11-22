<?php

declare(strict_types=1);

namespace Waffle\Factory;

use Psr\Http\Server\RequestHandlerInterface;
use Waffle\Commons\Contracts\Container\ContainerInterface;
use Waffle\Commons\Contracts\EventDispatcher\EventDispatcherInterface;
use Waffle\Commons\Contracts\Handler\ArgumentResolverInterface;
use Waffle\Commons\Contracts\Serializer\DtoSerializerInterface;
use Waffle\Commons\Contracts\Service\ReflectionServiceInterface;
use Waffle\Handler\ControllerArgumentResolver;
use Waffle\Handler\ControllerDispatcher;
use Waffle\Service\ReflectionService;

/**
 * Fills the kernel's empty terminal-handler slot at boot: binds a
 * {@see ControllerDispatcher} under `RequestHandlerInterface`, reusing the
 * container's reflection service, argument resolver and serializer when the
 * application registered them, and binding a default for each one it did not.
 *
 * A pre-registered handler wins: the factory then touches nothing. Resolving the
 * infra slots through a SecureContainer would run controller-grade security
 * analysis over framework plumbing, so that early return is deliberate.
 *
 * @internal boot-time collaborator of {@see \Waffle\Abstract\AbstractKernel}.
 */
final readonly class DefaultTerminalHandlerFactory
{
    public function __construct(
        private ContainerInterface $container,
        private ?EventDispatcherInterface $dispatcher = null,
    ) {}

    public function register(): void
    {
        if ($this->container->has(RequestHandlerInterface::class)) {
            return;
        }

        // Each lookup is gated by container.has() + a type check, so a permissive
        // blanket-has() test double cannot starve the kernel of its deps.
        $reflectionService = $this->resolveOrDefault(
            ReflectionServiceInterface::class,
            static fn(): ReflectionServiceInterface => new ReflectionService(),
        );

        $serializer = $this->registeredSerializer();

        $argumentResolver = $this->resolveOrDefault(
            ArgumentResolverInterface::class,
            fn(): ArgumentResolverInterface => new ControllerArgumentResolver(
                $this->container,
                $reflectionService,
                $serializer,
            ),
        );

        $this->container->set(
            RequestHandlerInterface::class,
            new ControllerDispatcher($this->container, $this->dispatcher, $argumentResolver, serializer: $serializer),
        );
    }

    /**
     * The serializer the application registered (API-02), if any: the default
     * argument resolver hydrates `#[Dto]` parameters with it, and the default
     * dispatcher writes returned `#[Dto]` objects with it.
     */
    private function registeredSerializer(): ?DtoSerializerInterface
    {
        if (!$this->container->has(DtoSerializerInterface::class)) {
            return null;
        }

        $serializer = $this->container->get(DtoSerializerInterface::class);

        return $serializer instanceof DtoSerializerInterface ? $serializer : null;
    }

    /**
     * The container-bound instance of `$interface` when it exists and has that
     * type; otherwise a default built by `$factory`, bound to the container.
     *
     * @template TService of object
     * @param class-string<TService> $interface
     * @param callable(): TService   $factory
     * @return TService
     */
    private function resolveOrDefault(string $interface, callable $factory): object
    {
        if ($this->container->has($interface)) {
            $candidate = $this->container->get($interface);
            if ($candidate instanceof $interface) {
                return $candidate;
            }
        }

        $instance = $factory();
        $this->container->set($interface, $instance);
        return $instance;
    }
}
