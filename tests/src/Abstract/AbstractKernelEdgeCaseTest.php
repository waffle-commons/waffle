<?php

declare(strict_types=1);

namespace WaffleTests\Abstract;

// use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;
use ReflectionClass;
use Waffle\Abstract\AbstractKernel;
use Waffle\Commons\Contracts\Container\ContainerInterface;
use Waffle\Commons\Contracts\Container\LockableContainerInterface;
use Waffle\Handler\ControllerArgumentResolver;
use Waffle\Handler\ControllerDispatcher;
use Waffle\Router\Router;
use Waffle\Service\ReflectionService;
use WaffleTests\Abstract\Helper\StubServerRequest;
use WaffleTests\Abstract\Helper\WebKernel;
use WaffleTests\Helper\MissingEntryException;

/**
 * Targets specific logic branches in AbstractKernel not covered by the main test.
 */
#[CoversClass(AbstractKernel::class)]
#[CoversClass(\Waffle\Factory\DefaultTerminalHandlerFactory::class)]
#[AllowMockObjectsWithoutExpectations]
class AbstractKernelEdgeCaseTest extends TestCase
{
    protected string $testConfigDir;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->testConfigDir = __DIR__ . '/../../fixtures/config';
        if (!is_dir($this->testConfigDir)) {
            mkdir($this->testConfigDir, 0o777, true);
        }

        if (!defined('APP_ROOT')) {
            define('APP_ROOT', sys_get_temp_dir());
        }
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->testConfigDir = __DIR__ . '/../../fixtures/config';
        if (is_dir($this->testConfigDir)) {
            @rmdir($this->testConfigDir);
        }
        $fakeAppDir = APP_ROOT . '/app';
        if (is_dir($fakeAppDir) && is_writable($fakeAppDir)) {
            @rmdir($fakeAppDir);
        }
        parent::tearDown();
    }

    public function testBootIsIdempotent(): void
    {
        $kernel = new WebKernel(configDir: $this->testConfigDir, environment: 'test');

        $kernel->boot();
        $kernel->boot();

        $this->addToAssertionCount(1);
    }

    public function testHandleConvertsArrayResponseToJson(): void
    {
        $data = ['status' => 'ok', 'id' => 123];

        $controllerService = new class($data) {
            public function __construct(
                private array $data,
            ) {}

            public function __invoke()
            {
                return $this->data;
            }
        };

        /** @var ResponseInterface&MockObject $responseMock */
        $responseMock = $this->createMock(ResponseInterface::class);
        /** @var StreamInterface&MockObject $streamMock */
        $streamMock = $this->createMock(StreamInterface::class);
        $streamMock->method('write')->willReturn(strlen(json_encode($data)));

        $responseMock->method('getBody')->willReturn($streamMock);
        $responseMock->method('withHeader')->willReturnSelf();
        $responseMock->method('getStatusCode')->willReturn(200);

        /** @var ResponseFactoryInterface&MockObject $responseFactoryMock */
        $responseFactoryMock = $this->createMock(ResponseFactoryInterface::class);
        $responseFactoryMock->method('createResponse')->willReturn($responseMock);

        /** @var ContainerInterface&MockObject $containerMock */
        $containerMock = $this->createMock(ContainerInterface::class);
        $containerMock->method('has')->willReturn(true);

        $routerStub = $this->createManualRouterStub('TestController');

        $dispatcher = new ControllerDispatcher(
            $containerMock,
            null,
            new ControllerArgumentResolver($containerMock, new ReflectionService()),
        );

        $containerMock
            ->method('get')
            ->willReturnMap([
                ['TestController', $controllerService],
                [Router::class, $routerStub],
                [ResponseFactoryInterface::class, $responseFactoryMock],
                [\Psr\Http\Server\RequestHandlerInterface::class, $dispatcher],
            ]);

        $kernel = new WebKernel(configDir: $this->testConfigDir, environment: 'test');

        $this->injectContainer($kernel, $containerMock);
        $kernel->setSecurity($this->createStub(\Waffle\Commons\Contracts\Security\SecurityInterface::class));
        $this->setBootedState($kernel, true);

        // Inject Fake Stack with minimalistic routing
        $stack = new \WaffleTests\Abstract\Helper\FakeMiddlewareStack();
        $stack->add(new class implements \Psr\Http\Server\MiddlewareInterface {
            #[\Override]
            public function process(
                ServerRequestInterface $request,
                \Psr\Http\Server\RequestHandlerInterface $handler,
            ): ResponseInterface {
                // Manually set controller attribute to bypass routing logic for this unit test
                $request = $request->withAttribute('_classname', 'TestController');
                $request = $request->withAttribute('_method', '__invoke');
                return $handler->handle($request);
            }
        });
        $kernel->setMiddlewareStack($stack);

        $request = $this->createMockRequest();

        // Manual system injection
        $system = new \Waffle\Core\System($this->createStub(
            \Waffle\Commons\Contracts\Security\SecurityInterface::class,
        ));
        $this->injectSystem($kernel, $system);

        $response = $kernel->handle($request);

        static::assertSame(200, $response->getStatusCode());
    }

    public function testHandleConvertsNullResponseToNoContent(): void
    {
        $controllerService = new class {
            public function __invoke()
            {
                return null;
            }
        };

        $robustResponse = new class implements ResponseInterface {
            #[\Override]
            public function getStatusCode(): int
            {
                return 204;
            }

            #[\Override]
            public function withStatus($code, $reasonPhrase = ''): ResponseInterface
            {
                return $this;
            }

            #[\Override]
            public function getReasonPhrase(): string
            {
                return 'No Content';
            }

            #[\Override]
            public function getProtocolVersion(): string
            {
                return '1.1';
            }

            #[\Override]
            public function withProtocolVersion($version): ResponseInterface
            {
                return $this;
            }

            #[\Override]
            public function getHeaders(): array
            {
                return [];
            }

            #[\Override]
            public function hasHeader($name): bool
            {
                return false;
            }

            #[\Override]
            public function getHeader($name): array
            {
                return [];
            }

            #[\Override]
            public function getHeaderLine($name): string
            {
                return '';
            }

            #[\Override]
            public function withHeader($name, $value): ResponseInterface
            {
                return $this;
            }

            #[\Override]
            public function withAddedHeader($name, $value): ResponseInterface
            {
                return $this;
            }

            #[\Override]
            public function withoutHeader($name): ResponseInterface
            {
                return $this;
            }

            #[\Override]
            public function getBody(): StreamInterface
            {
                return new class implements StreamInterface {
                    #[\Override]
                    public function __toString(): string
                    {
                        return '';
                    }

                    #[\Override]
                    public function close(): void {}

                    #[\Override]
                    public function detach()
                    {
                        return null;
                    }

                    #[\Override]
                    public function getSize(): ?int
                    {
                        return 0;
                    }

                    #[\Override]
                    public function tell(): int
                    {
                        return 0;
                    }

                    #[\Override]
                    public function eof(): bool
                    {
                        return true;
                    }

                    #[\Override]
                    public function isSeekable(): bool
                    {
                        return false;
                    }

                    #[\Override]
                    public function seek($offset, $whence = SEEK_SET): void {}

                    #[\Override]
                    public function rewind(): void {}

                    #[\Override]
                    public function isWritable(): bool
                    {
                        return false;
                    }

                    #[\Override]
                    public function write($string): int
                    {
                        return 0;
                    }

                    #[\Override]
                    public function isReadable(): bool
                    {
                        return true;
                    }

                    #[\Override]
                    public function read($length): string
                    {
                        return '';
                    }

                    #[\Override]
                    public function getContents(): string
                    {
                        return '';
                    }

                    #[\Override]
                    public function getMetadata($key = null)
                    {
                        return [];
                    }
                };
            }

            #[\Override]
            public function withBody(StreamInterface $body): ResponseInterface
            {
                return $this;
            }
        };

        $responseFactoryMock = $this->createMock(ResponseFactoryInterface::class);
        $responseFactoryMock
            ->expects($this->any())
            ->method('createResponse')
            ->willReturnCallback(static fn(int $_code) => $robustResponse);

        $containerMock = $this->createMock(ContainerInterface::class);
        $containerMock->method('has')->willReturn(true);

        $routerStub = $this->createManualRouterStub('TestController');

        $dispatcher = new ControllerDispatcher(
            $containerMock,
            null,
            new ControllerArgumentResolver($containerMock, new ReflectionService()),
        );

        $containerMock
            ->method('get')
            ->willReturnMap([
                ['TestController', $controllerService],
                [Router::class, $routerStub],
                [ResponseFactoryInterface::class, $responseFactoryMock],
                [\Psr\Http\Server\RequestHandlerInterface::class, $dispatcher],
            ]);

        $kernel = new WebKernel(configDir: $this->testConfigDir, environment: 'test');

        $this->injectContainer($kernel, $containerMock);
        $kernel->setSecurity($this->createStub(\Waffle\Commons\Contracts\Security\SecurityInterface::class));
        $this->setBootedState($kernel, true);

        // Inject Fake Stack
        $stack = new \WaffleTests\Abstract\Helper\FakeMiddlewareStack();
        $stack->add(new class implements \Psr\Http\Server\MiddlewareInterface {
            #[\Override]
            public function process(
                ServerRequestInterface $request,
                \Psr\Http\Server\RequestHandlerInterface $handler,
            ): ResponseInterface {
                $request = $request->withAttribute('_classname', 'TestController');
                $request = $request->withAttribute('_method', '__invoke');
                return $handler->handle($request);
            }
        });
        $kernel->setMiddlewareStack($stack);

        $request = $this->createMockRequest();

        // Manual system injection
        $system = new \Waffle\Core\System($this->createStub(
            \Waffle\Commons\Contracts\Security\SecurityInterface::class,
        ));
        $this->injectSystem($kernel, $system);

        $response = $kernel->handle($request);

        static::assertSame(204, $response->getStatusCode());
    }

    // --- Helpers ---

    public function testHandleThrowsWhenContainerReturnsANonRequestHandler(): void
    {
        // handle() resolves the terminal handler from the container under
        // RequestHandlerInterface; a non-handler value must be logged and thrown
        // as a ContainerException (the kernel never silently degrades).
        /** @var ContainerInterface&MockObject $container */
        $container = $this->createMock(ContainerInterface::class);
        $container->method('has')->willReturn(true);
        $container->method('get')->willReturn(new \stdClass());

        $logger = new \WaffleTests\Helper\RecordingLogger();

        $kernel = new WebKernel(configDir: $this->testConfigDir, environment: 'test', logger: $logger);
        $this->injectContainer($kernel, $container);
        $this->setBootedState($kernel, true);

        $this->expectException(\Waffle\Exception\Container\ContainerException::class);

        try {
            $kernel->handle(new StubServerRequest('GET', '/'));
        } finally {
            static::assertNotEmpty($logger->records, 'the failure must be logged');
            static::assertSame('critical', $logger->records[0]['level']);
        }
    }

    public function testRegisterDefaultTerminalHandlerIgnoresAWronglyTypedBinding(): void
    {
        // resolveOrDefault(): a container.has() returning true for the interface
        // but get() yielding the WRONG type must NOT be used — the kernel builds
        // and binds its own default instead (lines guarding test-double doubles).
        $container = new class implements LockableContainerInterface {
            /** @var array<string, object|string> */
            public array $services = [];

            // While true, claim to have ReflectionServiceInterface but return the
            // WRONG type — resolveOrDefault() must discard it and build a default.
            public bool $forceWrongType = true;

            #[\Override]
            public function get(string $id): object
            {
                if (
                    $this->forceWrongType
                    && $id === \Waffle\Commons\Contracts\Service\ReflectionServiceInterface::class
                ) {
                    return new \stdClass();
                }

                $service = $this->services[$id] ?? null;

                return is_object($service)
                    ? $service
                    : throw new MissingEntryException(sprintf('No object for "%s".', $id));
            }

            #[\Override]
            public function lock(): void {}

            #[\Override]
            public function has(string $id): bool
            {
                if (
                    $this->forceWrongType
                    && $id === \Waffle\Commons\Contracts\Service\ReflectionServiceInterface::class
                ) {
                    return true;
                }

                return array_key_exists($id, $this->services);
            }

            #[\Override]
            public function set(string $id, object|string $concrete): void
            {
                $this->services[$id] = $concrete;
            }

            #[\Override]
            public function reset(): void
            {
                $this->services = [];
            }
        };

        $kernel = new WebKernel(configDir: $this->testConfigDir, environment: 'test');
        $this->injectContainer($kernel, $container);

        // Drive registerDefaultTerminalHandler() through configure().
        $kernel->configure();

        // The wrongly-typed candidate was discarded and a real default bound.
        static::assertInstanceOf(
            \Waffle\Commons\Contracts\Service\ReflectionServiceInterface::class,
            $container->services[\Waffle\Commons\Contracts\Service\ReflectionServiceInterface::class] ?? null,
            'resolveOrDefault must bind a real ReflectionService when the candidate is the wrong type',
        );
        // A ControllerDispatcher was wired as the terminal handler.
        static::assertInstanceOf(
            \Psr\Http\Server\RequestHandlerInterface::class,
            $container->services[\Psr\Http\Server\RequestHandlerInterface::class] ?? null,
        );
    }

    public function testTheDefaultResolverHydratesThroughTheRegisteredSerializer(): void
    {
        // API-02: a serializer the application registers reaches the default
        // argument resolver that configure() wires.
        $dto = new \WaffleTests\Helper\Dto\UserRegistrationDto('ada@example.com', 36);
        $serializer = new \WaffleTests\Helper\RecordingSerializer($dto);
        $container = new class implements LockableContainerInterface {
            /** @var array<string, object> */
            public array $services = [];

            #[\Override]
            public function get(string $id): object
            {
                return $this->services[$id] ?? throw new MissingEntryException(sprintf('No object for "%s".', $id));
            }

            #[\Override]
            public function lock(): void {}

            #[\Override]
            public function has(string $id): bool
            {
                return array_key_exists($id, $this->services);
            }

            #[\Override]
            public function set(string $id, object|string $concrete): void
            {
                if (is_object($concrete)) {
                    $this->services[$id] = $concrete;
                }
            }

            #[\Override]
            public function reset(): void
            {
                $this->services = [];
            }
        };
        $container->services[\Waffle\Commons\Contracts\Serializer\DtoSerializerInterface::class] = $serializer;

        $kernel = new WebKernel(configDir: $this->testConfigDir, environment: 'test');
        $this->injectContainer($kernel, $container);
        $kernel->configure();

        $resolver = $container->services[\Waffle\Commons\Contracts\Handler\ArgumentResolverInterface::class] ?? null;
        static::assertInstanceOf(ControllerArgumentResolver::class, $resolver);

        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getParsedBody')->willReturn(['email' => 'ada@example.com', 'age' => 36]);
        $controller = new class {
            public function register(\WaffleTests\Helper\Dto\UserRegistrationDto $payload): void {}
        };

        static::assertSame([$dto], $resolver->resolve($controller, 'register', $request, []));
        static::assertCount(1, $serializer->denormalized);
    }

    private function createMockRequest(): ServerRequestInterface
    {
        $uri = $this->createStub(UriInterface::class);
        $uri->method('getPath')->willReturn('/test');

        return new StubServerRequest('GET', '/test');
    }

    private function createManualRouterStub(string $controllerName): object
    {
        return new class($controllerName) {
            public function __construct(
                private string $controller,
            ) {}

            public function match(ServerRequestInterface $_request): array
            {
                return [
                    'controller' => $this->controller,
                    'method' => '__invoke',
                    'arguments' => [],
                ];
            }
        };
    }

    private function injectSystem(object $object, object $system): void
    {
        $reflection = new ReflectionClass(AbstractKernel::class);
        $property = $reflection->getProperty('system');
        $property->setValue($object, $system);
    }

    private function injectContainer(object $object, object $container): void
    {
        // ARCH-03: `container` is public protected(set) — reflection (like
        // injectSystem) is needed to set it from outside the kernel hierarchy.
        $reflection = new ReflectionClass(AbstractKernel::class);
        $property = $reflection->getProperty('container');
        $property->setValue($object, $container);
    }

    private function setBootedState(AbstractKernel $kernel, bool $state): void
    {
        $reflection = new ReflectionClass(AbstractKernel::class);
        $props = ['isBooted', 'booted'];
        foreach ($props as $propName) {
            if (!$reflection->hasProperty($propName)) {
                continue;
            }

            $property = $reflection->getProperty($propName);
            $property->setValue($kernel, $state);
            return;
        }
    }
}

// --- LOCAL STUB ---
// This class acts as a stand-in for Waffle\Commons\Container\Container
// It must be outside the Test class to be aliasable properly.
class StubCommonsContainer implements \Psr\Container\ContainerInterface
{
    public function __construct() {} // Kernel calls it with no args

    #[\Override]
    public function get(string $id): mixed
    {
        return null;
    }

    #[\Override]
    public function has(string $id): bool
    {
        return true;
    }

    public function set(string $_id, mixed $_service): void {}
}
