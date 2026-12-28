<?php

declare(strict_types=1);

namespace WaffleTests\Handler;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Waffle\Abstract\AbstractController;
use Waffle\Commons\Contracts\Container\ContainerInterface;
use Waffle\Commons\Contracts\Exception\WaffleExceptionInterface;
use Waffle\Commons\Contracts\Handler\ResponseConverterInterface;
use Waffle\Commons\Contracts\Handler\ResponseFactoryAwareInterface;
use Waffle\Exception\ControllerDispatchException;
use Waffle\Handler\ControllerArgumentResolver;
use Waffle\Handler\ControllerDispatcher;
use Waffle\Service\ReflectionService;
use WaffleTests\Abstract\StubResponse;

#[AllowMockObjectsWithoutExpectations]
class ControllerDispatcherTest extends TestCase
{
    private ContainerInterface&MockObject $container;
    private ServerRequestInterface $request;
    private ControllerDispatcher $dispatcher;

    #[\Override]
    protected function setUp(): void
    {
        $this->container = $this->createMock(ContainerInterface::class);
        $this->request = $this->createStub(ServerRequestInterface::class);
        $this->dispatcher = new ControllerDispatcher(
            $this->container,
            null,
            new ControllerArgumentResolver($this->container, new ReflectionService()),
        );
    }

    public function testHandleThrowsExceptionIfAttributesMissing(): void
    {
        $this->request
            ->method('getAttribute')
            ->willReturnMap([
                ['_classname', null, null],
                ['_method',    null, null],
            ]);

        $this->expectException(ControllerDispatchException::class);
        $this->expectExceptionMessage('Pipeline Error: No controller defined');

        $this->dispatcher->handle($this->request);
    }

    public function testHandleThrowsExceptionIfAttributesInvalid(): void
    {
        $this->request
            ->method('getAttribute')
            ->willReturnMap([
                ['_classname', null, 123], // Invalid type
                ['_method',    null, 'index'],
            ]);

        $this->expectException(ControllerDispatchException::class);
        $this->expectExceptionMessage('Pipeline Error: Invalid controller attributes');

        $this->dispatcher->handle($this->request);
    }

    public function testHandleRejectsAnUnknownControllerWithoutMutatingTheContainer(): void
    {
        // M-kernel-19: a controller id the container cannot serve is a dispatcher
        // error naming it; the dispatcher never registers a definition at request time.
        $className = 'MyController';
        $this->request
            ->method('getAttribute')
            ->willReturnMap([
                ['_classname', null, $className],
                ['_method', null, 'index'],
                ['_params', [], []],
            ]);

        /** @var ContainerInterface&MockObject $container */
        $this->container = $this->createMock(ContainerInterface::class);
        $this->container->expects($this->once())->method('has')->with($className)->willReturn(false);
        $this->container->expects($this->never())->method('set');
        $this->container->expects($this->never())->method('get');

        $this->dispatcher = new ControllerDispatcher(
            $this->container,
            null,
            new ControllerArgumentResolver($this->container, new ReflectionService()),
        );

        try {
            $this->dispatcher->handle($this->request);
            static::fail('A controller that is no class and no definition must be refused.');
        } catch (ControllerDispatchException $refusal) {
            static::assertStringStartsWith(
                'Dispatcher Error: Controller "MyController" is not registered',
                $refusal->getMessage(),
            );
            // The type the dispatcher threw before still catches it, and so does the framework's own root.
            static::assertInstanceOf(\RuntimeException::class, $refusal);
            static::assertInstanceOf(WaffleExceptionInterface::class, $refusal);
        }
    }

    public function testHandleThrowsExceptionIfMethodNotFound(): void
    {
        $className = 'MyController';
        $this->request
            ->method('getAttribute')
            ->willReturnMap([
                ['_classname', null, $className],
                ['_method',    null, 'missingMethod'],
            ]);

        $controller = new class {};
        $this->container->method('has')->willReturn(true);
        $this->container->method('get')->willReturn($controller);

        $this->expectException(ControllerDispatchException::class);
        $this->expectExceptionMessage('Dispatcher Error: Method "missingMethod" not found');

        $this->dispatcher->handle($this->request);
    }

    public function testHandleWarnsButDoesNotCrashIfResponseFactoryMissing(): void
    {
        $controller = new class extends AbstractController {
            public function index()
            {
                return new StubResponse(200);
            }
        };
        $className = get_class($controller);

        $this->request
            ->method('getAttribute')
            ->willReturnMap([
                ['_classname', null, $className],
                ['_method', null, 'index'],
                ['_params', [], []],
            ]);

        $this->container
            ->method('has')
            ->willReturnMap([
                [$className,                      true],
                [ResponseFactoryInterface::class, false],
            ]);

        $this->container->method('get')->with($className)->willReturn($controller);

        $response = $this->dispatcher->handle($this->request);
        static::assertInstanceOf(ResponseInterface::class, $response);
    }

    public function testResolveArgumentsAutoCastsBuiltins(): void
    {
        $controller = new class {
            public $args = [];

            public function action(int $id, bool $flag, float $amount, string $slug)
            {
                $this->args = [$id, $flag, $amount, $slug];
                return new StubResponse(200);
            }
        };

        $this->request
            ->method('getAttribute')
            ->willReturnMap([
                ['_classname', null, 'C'],
                ['_method', null, 'action'],
                ['_params', [], ['id' => '123', 'flag' => 'true', 'amount' => '10.5', 'slug' => 'foo']],
            ]);

        $this->container->method('has')->willReturnCallback(static fn(string $id): bool => $id === 'C');
        $this->container->method('get')->willReturn($controller);

        $this->dispatcher->handle($this->request);

        static::assertSame(123, $controller->args[0]);
        static::assertTrue($controller->args[1]);
        static::assertSame(10.5, $controller->args[2]);
        static::assertSame('foo', $controller->args[3]);
    }

    public function testResolveArgumentsHandlesNullable(): void
    {
        $controller = new class {
            public $calledWith = 'not-null';

            public function action(?string $optional)
            {
                $this->calledWith = $optional;
                return new StubResponse(200);
            }
        };

        $this->request
            ->method('getAttribute')
            ->willReturnMap([
                ['_classname', null, 'C'],
                ['_method', null, 'action'],
                ['_params', [], []],
            ]);

        $this->container->method('has')->willReturnCallback(static fn(string $id): bool => $id === 'C');
        $this->container->method('get')->willReturn($controller);

        $this->dispatcher->handle($this->request);

        static::assertNull($controller->calledWith);
    }

    public function testResolveArgumentsMaintainsDefaultValues(): void
    {
        $controller = new class {
            public $val;

            public function action($d = 'default')
            {
                $this->val = $d;
                return new StubResponse(200);
            }
        };

        $this->request
            ->method('getAttribute')
            ->willReturnMap([
                ['_classname', null, 'C'],
                ['_method', null, 'action'],
                ['_params', [], []],
            ]);

        $this->container->method('has')->willReturnCallback(static fn(string $id): bool => $id === 'C');
        $this->container->method('get')->willReturn($controller);
        $this->dispatcher->handle($this->request);

        static::assertSame('default', $controller->val);
    }

    public function testResolveArgumentsThrowsExceptionForUnresolvable(): void
    {
        $controller = new class {
            public function action(\stdClass $_required)
            {
                return new StubResponse(200);
            }
        };

        $this->request
            ->method('getAttribute')
            ->willReturnMap([
                ['_classname', null, 'C'],
                ['_method', null, 'action'],
                ['_params', [], []],
            ]);

        $this->container->method('has')->willReturnCallback(static fn(string $id): bool => $id === 'C');
        $this->container->method('get')->willReturn($controller);

        $this->expectException(ControllerDispatchException::class);
        $this->expectExceptionMessage('cannot be resolved');

        $this->dispatcher->handle($this->request);
    }

    public function testHandlesResponseConversionError(): void
    {
        $controller = new class {
            public function action()
            {
                return 123;
            } // Int return not supported
        };

        $this->request
            ->method('getAttribute')
            ->willReturnMap([
                ['_classname', null, 'C'],
                ['_method', null, 'action'],
                ['_params', [], []],
            ]);

        // Redefine container behavior accurately
        $c = $this->createStub(ContainerInterface::class);
        $c->method('has')->willReturnMap([
            ['C',                             true],
            [ResponseFactoryInterface::class, true],
        ]);
        $c->method('get')->willReturnMap([
            ['C', $controller],
            [ResponseFactoryInterface::class, $this->createStub(ResponseFactoryInterface::class)],
        ]);

        $d = new ControllerDispatcher($c, null, new ControllerArgumentResolver($c, new ReflectionService()));

        $this->expectException(ControllerDispatchException::class);
        $this->expectExceptionMessage('no conversion strategy matched');

        $d->handle($this->request);
    }

    public function testHandleThrowsExceptionIfFactoryMissingForArrayReturn(): void
    {
        $controller = new class {
            public function action()
            {
                return ['foo' => 'bar'];
            }
        };

        $this->request
            ->method('getAttribute')
            ->willReturnMap([
                ['_classname', null, 'C'],
                ['_method', null, 'action'],
                ['_params', [], []],
            ]);

        $c = $this->createStub(ContainerInterface::class);
        $c->method('has')->willReturnMap([
            ['C',                             true],
            [ResponseFactoryInterface::class, false],
        ]); // Factory missing
        $c->method('get')->willReturnMap([['C', $controller]]);

        $d = new ControllerDispatcher($c, null, new ControllerArgumentResolver($c, new ReflectionService()));

        $this->expectException(ControllerDispatchException::class);
        $this->expectExceptionMessage('no conversion strategy matched');

        $d->handle($this->request);
    }

    public function testHandleInjectsResponseFactoryIntoAwareController(): void
    {
        $factory = $this->createStub(ResponseFactoryInterface::class);
        $controller = new class implements ResponseFactoryAwareInterface {
            public ?ResponseFactoryInterface $injected = null;

            #[\Override]
            public function setResponseFactory(ResponseFactoryInterface $responseFactory): void
            {
                $this->injected = $responseFactory;
            }

            public function index(): ResponseInterface
            {
                return new StubResponse(200);
            }
        };

        $this->request
            ->method('getAttribute')
            ->willReturnMap([
                ['_classname', null, 'C'],
                ['_method', null, 'index'],
                ['_params', [], []],
            ]);

        $c = $this->createStub(ContainerInterface::class);
        $c->method('has')->willReturnMap([
            ['C',                             true],
            [ResponseFactoryInterface::class, true],
        ]);
        $c->method('get')->willReturnMap([
            ['C',                             $controller],
            [ResponseFactoryInterface::class, $factory],
        ]);

        $d = new ControllerDispatcher($c, null, new ControllerArgumentResolver($c, new ReflectionService()));
        $d->handle($this->request);

        static::assertSame($factory, $controller->injected);
    }

    public function testHandleDoesNotInjectFactoryWhenControllerIsNotAware(): void
    {
        // The controller exposes a setResponseFactory() method but does NOT
        // implement ResponseFactoryAwareInterface. ARCH-05 switched the dispatcher
        // from a method_exists() heuristic to an instanceof check, so this
        // look-alike method must be ignored.
        $factory = $this->createStub(ResponseFactoryInterface::class);
        $controller = new class {
            public ?ResponseFactoryInterface $injected = null;

            public function setResponseFactory(ResponseFactoryInterface $responseFactory): void
            {
                $this->injected = $responseFactory;
            }

            public function index(): ResponseInterface
            {
                return new StubResponse(200);
            }
        };

        $this->request
            ->method('getAttribute')
            ->willReturnMap([
                ['_classname', null, 'C'],
                ['_method', null, 'index'],
                ['_params', [], []],
            ]);

        $c = $this->createStub(ContainerInterface::class);
        $c->method('has')->willReturnMap([
            ['C',                             true],
            [ResponseFactoryInterface::class, true],
        ]);
        $c->method('get')->willReturnMap([
            ['C',                             $controller],
            [ResponseFactoryInterface::class, $factory],
        ]);

        $d = new ControllerDispatcher($c, null, new ControllerArgumentResolver($c, new ReflectionService()));
        $d->handle($this->request);

        static::assertNull($controller->injected);
    }

    public function testAnOpenResourceResultIsRefusedBeforeAnyConverter(): void
    {
        $stream = fopen('php://memory', 'rb');
        static::assertIsResource($stream);

        $this->expectException(ControllerDispatchException::class);
        $this->expectExceptionMessage('returned a resource (stream), which no response can carry.');

        try {
            $this->dispatchActionReturning(static fn() => $stream);
        } finally {
            fclose($stream);
        }
    }

    public function testAClosedResourceResultIsRefusedBeforeAnyConverter(): void
    {
        $stream = fopen('php://memory', 'rb');
        static::assertIsResource($stream);
        fclose($stream);

        $this->expectException(ControllerDispatchException::class);
        $this->expectExceptionMessage('returned a resource (closed), which no response can carry.');

        $this->dispatchActionReturning(static fn() => $stream);
    }

    public function testAResourceInAnArrayResultIsRefusedBeforeAnyConverter(): void
    {
        $stream = fopen('php://memory', 'rb');
        static::assertIsResource($stream);

        $this->expectException(ControllerDispatchException::class);
        $this->expectExceptionMessage('holds a resource (stream) at "file", which is not a value.');

        try {
            $this->dispatchActionReturning(static fn() => ['file' => $stream]);
        } finally {
            fclose($stream);
        }
    }

    public function testRouteParametersThatAreNotAMapAreAPipelineError(): void
    {
        $this->expectException(ControllerDispatchException::class);
        $this->expectExceptionMessage('Pipeline Error: Invalid route parameters.');

        $this->dispatchActionReturning(static fn(): string => 'unused', params: 'id=42');
    }

    public function testARouteParameterThatIsNotAStringIsAPipelineError(): void
    {
        $this->expectException(ControllerDispatchException::class);
        $this->expectExceptionMessage('Pipeline Error: Invalid route parameter "id".');

        $this->dispatchActionReturning(static fn(): string => 'unused', params: ['id' => 42]);
    }

    /** Dispatches a controller whose action returns what `$produce` gives, through a converter that never runs. */
    /** @param array<array-key, int|string>|string $params The `_params` attribute the request carries. */
    private function dispatchActionReturning(\Closure $produce, array|string $params = []): void
    {
        $controller = new class($produce) {
            public function __construct(
                private \Closure $produce,
            ) {}

            public function action()
            {
                return ($this->produce)();
            }
        };

        $this->request
            ->method('getAttribute')
            ->willReturnMap([
                ['_classname', null, 'C'],
                ['_method', null, 'action'],
                ['_params', [], $params],
            ]);
        $this->container->method('has')->willReturnCallback(static fn(string $id): bool => $id === 'C');
        $this->container->method('get')->willReturn($controller);

        $converter = $this->createMock(ResponseConverterInterface::class);
        $converter->expects($this->never())->method('convert');

        new ControllerDispatcher(
            $this->container,
            null,
            new ControllerArgumentResolver($this->container, new ReflectionService()),
            $converter,
        )->handle($this->request);
    }
}
