<?php

declare(strict_types=1);

namespace WaffleTests\Abstract;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Waffle\Abstract\AbstractKernel;
use Waffle\Commons\Contracts\Config\ConfigInterface;
use Waffle\Commons\Contracts\Pipeline\MiddlewareStackInterface;
use Waffle\Commons\Contracts\Security\SecurityInterface;
use Waffle\Exception\InvalidConfigurationException;
use Waffle\Factory\DefaultTerminalHandlerFactory;
use WaffleTests\Helper\MockContainer;

/**
 * The application root comes from the `waffle.paths.root` configuration key, the
 * `APP_ROOT` constant serving only as the fallback; an empty configured root is a
 * configuration error, never an undefined-constant Error at boot.
 */
#[CoversClass(AbstractKernel::class)]
#[CoversClass(DefaultTerminalHandlerFactory::class)]
#[AllowMockObjectsWithoutExpectations]
final class AbstractKernelRootTest extends TestCase
{
    private string $root = '';

    #[\Override]
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/waffle_root_' . bin2hex(random_bytes(6));
        mkdir($this->root . '/services', 0o777, true);
        file_put_contents(
            $this->root . '/services/RootedService.php',
            "<?php\n\nnamespace WaffleTests\\Rooted;\n\nfinal class RootedService {}\n",
        );
    }

    #[\Override]
    protected function tearDown(): void
    {
        unlink($this->root . '/services/RootedService.php');
        rmdir($this->root . '/services');
        rmdir($this->root);
    }

    private function kernel(?string $root, MockContainer $container): AbstractKernel
    {
        $config = $this->createMock(ConfigInterface::class);
        $config
            ->method('getString')
            ->willReturnCallback(static fn(string $key): ?string => match ($key) {
                'waffle.paths.root' => $root,
                'waffle.paths.services' => 'services',
                default => null,
            });

        return new class(
            $config,
            $container,
            $this->createStub(SecurityInterface::class),
            $this->createStub(MiddlewareStackInterface::class),
            new NullLogger(),
        ) extends AbstractKernel {};
    }

    public function testConfiguredRootDrivesTheServiceScan(): void
    {
        $container = new MockContainer();

        $this->kernel($this->root, $container)->configure();

        static::assertTrue($container->has('WaffleTests\\Rooted\\RootedService'));
    }

    public function testEmptyConfiguredRootIsAConfigurationError(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('waffle.paths.root');

        $this->kernel('', new MockContainer())->configure();
    }
}
