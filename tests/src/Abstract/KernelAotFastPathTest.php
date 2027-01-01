<?php

declare(strict_types=1);

namespace WaffleTests\Abstract;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use Waffle\Abstract\AbstractKernel;
use Waffle\Commons\Contracts\Config\ConfigInterface;
use Waffle\Commons\Contracts\Container\CompiledContainerInterface;
use Waffle\Commons\Contracts\Container\ContainerInterface;
use Waffle\Commons\Contracts\Security\SecurityInterface;
use Waffle\Factory\CompiledContainerLoader;
use Waffle\Kernel;
use WaffleTests\Abstract\Helper\FakeMiddlewareStack;
use WaffleTests\AbstractTestCase as TestCase;
use WaffleTests\Helper\MockContainer;
use WaffleTests\Helper\RecordingLogger;

/**
 * Covers the AOT-01 fast-path wiring inside {@see AbstractKernel::configure()}:
 * with WAFFLE_AOT=1 + a valid artifact at APP_ROOT/var/cache the kernel swaps in
 * the compiled container (serving the same services); with the artifact missing it
 * keeps the reflection container.
 *
 * @deprecated since 0.1.0-beta8: tests the deprecated swap; removed with it in 1.0.0-RC1
 */
#[CoversClass(AbstractKernel::class)]
#[CoversClass(\Waffle\Factory\DefaultTerminalHandlerFactory::class)]
#[AllowMockObjectsWithoutExpectations]
final class KernelAotFastPathTest extends TestCase
{
    private ?string $previousFlag = null;
    private ?string $previousEnv = null;
    private string $artifactPath = '';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $flag = getenv(CompiledContainerLoader::ENV_FLAG);
        $this->previousFlag = $flag === false ? null : $flag;
        $env = getenv('APP_ENV');
        $this->previousEnv = $env === false ? null : $env;
        // The test environment loads a writable artifact; production refuses one (S-A08-02).
        putenv('APP_ENV=test');
        $this->artifactPath = APP_ROOT . '/' . CompiledContainerLoader::DEFAULT_ARTIFACT;
    }

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->previousFlag === null) {
            putenv(CompiledContainerLoader::ENV_FLAG);
        } else {
            putenv(CompiledContainerLoader::ENV_FLAG . '=' . $this->previousFlag);
        }

        if ($this->previousEnv === null) {
            putenv('APP_ENV');
        } else {
            putenv('APP_ENV=' . $this->previousEnv);
        }

        if (is_file($this->artifactPath)) {
            @unlink($this->artifactPath);
        }
        parent::tearDown();
    }

    private function makeConfig(?string $artifact = null): ConfigInterface
    {
        /** @var ConfigInterface&MockObject $config */
        $config = $this->createMock(ConfigInterface::class);
        $config->method('getString')->willReturnCallback(static fn(string $key): ?string => $key
            === 'waffle.paths.compiled_container'
                ? $artifact
                : null);

        return $config;
    }

    private function makeKernel(
        ContainerInterface $container,
        RecordingLogger $logger,
        ?ConfigInterface $config = null,
    ): Kernel {
        /** @var SecurityInterface&MockObject $security */
        $security = $this->createMock(SecurityInterface::class);

        return new class(
            $config ?? $this->makeConfig(),
            $container,
            $security,
            new FakeMiddlewareStack(),
            $logger,
        ) extends Kernel {
            public function exposeContainer(): ContainerInterface
            {
                return $this->container;
            }
        };
    }

    private function writeValidArtifact(): void
    {
        $dir = dirname($this->artifactPath);
        if (!is_dir($dir)) {
            mkdir($dir, 0o777, true);
        }

        // The generated class composes the runtime container by the contract type,
        // so the MockContainer used in tests satisfies its constructor.
        $source = <<<PHP
            <?php

            declare(strict_types=1);

            namespace Waffle\\Generated;

            if (!\\class_exists(\\Waffle\\Generated\\CompiledContainer::class, false)) {
                final class CompiledContainer implements \\Waffle\\Commons\\Contracts\\Container\\CompiledContainerInterface
                {
                    public function __construct(
                        private readonly \\Waffle\\Commons\\Contracts\\Container\\ContainerInterface \$runtime,
                    ) {}

                    #[\\Override]
                    public function get(string \$id): object { return \$this->runtime->get(\$id); }

                    #[\\Override]
                    public function has(string \$id): bool { return \$this->runtime->has(\$id); }

                    #[\\Override]
                    public function set(string \$id, object|string \$concrete): void { \$this->runtime->set(\$id, \$concrete); }

                    #[\\Override]
                    public function reset(): void { \$this->runtime->reset(); }
                }
            }
            PHP;
        file_put_contents($this->artifactPath, $source);
    }

    public function testAotEnabledWithArtifactSwapsInCompiledContainer(): void
    {
        putenv(CompiledContainerLoader::ENV_FLAG . '=1');
        $this->writeValidArtifact();

        $runtime = new MockContainer();
        $marker = new \stdClass();
        $runtime->set('service.marker', $marker);

        $logger = new RecordingLogger();
        $kernel = $this->makeKernel($runtime, $logger);
        $kernel->boot()->configure();

        $container = $kernel->exposeContainer();
        static::assertInstanceOf(CompiledContainerInterface::class, $container);
        // Same service graph through the compiled container.
        static::assertSame($marker, $container->get('service.marker'));
    }

    public function testAotEnabledWithoutArtifactFallsBackToReflection(): void
    {
        putenv(CompiledContainerLoader::ENV_FLAG . '=1');
        if (is_file($this->artifactPath)) {
            unlink($this->artifactPath);
        }

        $runtime = new MockContainer();
        $logger = new RecordingLogger();
        $kernel = $this->makeKernel($runtime, $logger);
        $kernel->boot()->configure();

        $container = $kernel->exposeContainer();
        // No artifact → the kernel keeps the reflection (runtime) container.
        static::assertNotInstanceOf(CompiledContainerInterface::class, $container);
        static::assertSame($runtime, $container);
        static::assertSame(['debug'], array_column($logger->records, 'level'), 'a missing artifact is no anomaly');
    }

    public function testDefaultPathKeepsReflectionContainer(): void
    {
        // No WAFFLE_AOT env at all → AOT is off, behaviour unchanged.
        putenv(CompiledContainerLoader::ENV_FLAG);

        $runtime = new MockContainer();
        $logger = new RecordingLogger();
        $kernel = $this->makeKernel($runtime, $logger);
        $kernel->boot()->configure();

        static::assertSame($runtime, $kernel->exposeContainer());
        static::assertSame([], $logger->records, 'no warning on the default (non-AOT) path');
    }

    public function testProductionRefusesAnArtifactTheWorkerCanWrite(): void
    {
        // S-A08-02: outside dev/test the kernel loads only a write-protected
        // artifact; a writable one is never included and the reflection container stays.
        putenv('APP_ENV=prod');
        putenv(CompiledContainerLoader::ENV_FLAG . '=1');
        $this->writeValidArtifact();

        $runtime = new MockContainer();
        $logger = new RecordingLogger();
        $kernel = $this->makeKernel($runtime, $logger);
        $kernel->boot()->configure();

        static::assertSame($runtime, $kernel->exposeContainer());
        static::assertStringContainsString('writable by the worker', $logger->records[0]['message'] ?? '');
    }

    public function testConfiguredArtifactPathIsUsed(): void
    {
        putenv(CompiledContainerLoader::ENV_FLAG . '=1');
        $absolute = APP_ROOT . '/var/cache/elsewhere/Compiled.php';

        $logger = new RecordingLogger();
        $kernel = $this->makeKernel(new MockContainer(), $logger, $this->makeConfig($absolute));
        $kernel->boot()->configure();
        static::assertSame($absolute, $logger->records[0]['context']['artifact'] ?? null);

        $relativeLogger = new RecordingLogger();
        $relative = $this->makeKernel(new MockContainer(), $relativeLogger, $this->makeConfig('build/Compiled.php'));
        $relative->boot()->configure();
        static::assertSame(
            APP_ROOT . DIRECTORY_SEPARATOR . 'build/Compiled.php',
            $relativeLogger->records[0]['context']['artifact'] ?? null,
        );
    }

    /**
     * AOT-07: a Resettable service must be reset AT MOST once per request, even
     * when it is reachable under two ids (e.g. a passthrough service that is also
     * an inlined service's dependency) AND the compiled container sits in the
     * reset path. The compiled container delegates reset() to the runtime, which
     * de-duplicates by object identity — so a single object reachable twice resets
     * exactly once.
     */
    public function testResettableServiceReachableTwiceIsResetOnlyOnceThroughAot(): void
    {
        putenv(CompiledContainerLoader::ENV_FLAG . '=1');
        $this->writeValidArtifact();

        $service = new class implements \Waffle\Commons\Contracts\Service\ResettableInterface {
            public int $resets = 0;

            #[\Override]
            public function reset(): void
            {
                ++$this->resets;
            }
        };

        // A runtime container whose reset() cascades to its Resettable instances,
        // de-duplicating by object identity (the real container's contract).
        $runtime = new class($service) extends MockContainer {
            /** @param object $service */
            public function __construct(object $service)
            {
                // Same object reachable under two distinct ids.
                $this->set('service.passthrough', $service);
                $this->set('service.inlined_dependency', $service);
            }

            #[\Override]
            public function reset(): void
            {
                $seen = [];
                foreach (['service.passthrough', 'service.inlined_dependency'] as $id) {
                    $instance = $this->get($id);
                    if (!$instance instanceof \Waffle\Commons\Contracts\Service\ResettableInterface) {
                        continue;
                    }
                    if (in_array($instance, $seen, true)) {
                        continue;
                    }
                    $seen[] = $instance;
                    $instance->reset();
                }
            }
        };

        $kernel = $this->makeKernel($runtime, new RecordingLogger());
        $kernel->boot()->configure();

        // Compiled container is in the path...
        static::assertInstanceOf(CompiledContainerInterface::class, $kernel->exposeContainer());

        $kernel->reset();
        $kernel->reset();

        // Two requests ⇒ two resets total (once each), NOT four — the duplicate
        // id never causes a second reset() within a single request.
        static::assertSame(2, $service->resets, 'reset() runs at most once per request, not once per id');
    }
}
