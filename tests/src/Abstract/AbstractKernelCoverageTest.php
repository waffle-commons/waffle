<?php

declare(strict_types=1);

namespace WaffleTests\Abstract;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Waffle\Abstract\AbstractKernel;
use Waffle\Commons\Contracts\Config\ConfigInterface;
use Waffle\Commons\Contracts\Container\ContainerInterface;
use Waffle\Commons\Contracts\Container\LockableContainerInterface;
use Waffle\Commons\Contracts\Pipeline\MiddlewareStackInterface;
use Waffle\Commons\Contracts\Security\SecurityInterface;
use Waffle\Exception\Container\ContainerException;

#[CoversClass(AbstractKernel::class)]
#[CoversClass(\Waffle\Factory\DefaultTerminalHandlerFactory::class)]
#[AllowMockObjectsWithoutExpectations]
class AbstractKernelCoverageTest extends TestCase
{
    private function makeKernel(
        ConfigInterface $config,
        ContainerInterface $container,
        SecurityInterface $security,
    ): AbstractKernel {
        return new class(
            $config,
            $container,
            $security,
            $this->createStub(MiddlewareStackInterface::class),
            new NullLogger(),
        ) extends AbstractKernel {};
    }

    public function testCollaboratorsAreExposedFromConstruction(): void
    {
        // ARCH-03: the required collaborators are injected at construction, so the
        // kernel is never half-built. `system` stays null until configure() wires it.
        $config = $this->createMock(ConfigInterface::class);
        $container = $this->createMock(LockableContainerInterface::class);

        $kernel = $this->makeKernel($config, $container, $this->createMock(SecurityInterface::class));

        static::assertSame($config, $kernel->config);
        static::assertSame($container, $kernel->container);
        static::assertNull($kernel->system);
    }

    public function testConfigureWiresSystemWithValidDeps(): void
    {
        $configMock = $this->createMock(ConfigInterface::class);
        // null paths skip the ContainerFactory directory scan.
        $configMock->method('getString')->willReturn(null);

        $containerMock = $this->createMock(LockableContainerInterface::class);

        $kernel = $this->makeKernel($configMock, $containerMock, $this->createMock(SecurityInterface::class));

        $kernel->configure();

        static::assertSame($containerMock, $kernel->container);
        static::assertNotNull($kernel->system);

        // A second configure() is a no-op: the kernel is configured once per worker.
        $system = $kernel->system;
        $kernel->configure();
        static::assertSame($system, $kernel->system);
    }

    public function testConfigureRefusesAContainerItCannotLock(): void
    {
        // D-076, D-081: a container left open to registration for the worker's lifetime is refused.
        $configMock = $this->createMock(ConfigInterface::class);
        $configMock->method('getString')->willReturn(null);

        $kernel = $this->makeKernel(
            $configMock,
            $this->createStub(ContainerInterface::class),
            $this->createMock(SecurityInterface::class),
        );

        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage('must implement ' . LockableContainerInterface::class);

        $kernel->configure();
    }
}
