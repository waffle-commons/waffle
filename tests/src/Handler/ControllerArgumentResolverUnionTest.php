<?php

declare(strict_types=1);

namespace WaffleTests\Handler;

use ArrayObject;
use Countable;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use stdClass;
use Traversable;
use Waffle\Commons\Contracts\Container\ContainerInterface;
use Waffle\Commons\Utils\Exception\ValidationException;
use Waffle\Exception\ControllerDispatchException;
use Waffle\Handler\ControllerArgumentResolver;
use Waffle\Handler\DtoHydrator;
use Waffle\Handler\RouteParameterCoercer;
use Waffle\Service\ReflectionService;

/**
 * Union- and intersection-typed controller parameters resolve instead of failing
 * with an Error: a route value first (coerced to the first builtin member it fits),
 * then the request, then the first member class the container holds, then the
 * default and the nullable fallbacks.
 */
#[CoversClass(ControllerArgumentResolver::class)]
#[CoversClass(RouteParameterCoercer::class)]
#[CoversClass(DtoHydrator::class)]
#[AllowMockObjectsWithoutExpectations]
final class ControllerArgumentResolverUnionTest extends TestCase
{
    private function resolver(?ContainerInterface $container = null): ControllerArgumentResolver
    {
        return new ControllerArgumentResolver(
            $container ?? $this->createStub(ContainerInterface::class),
            new ReflectionService(),
        );
    }

    public function testUnionRouteParameterWithStringMemberKeepsTheRawValue(): void
    {
        $controller = new class {
            public function show(int|string $id): void {}
        };

        $args = $this->resolver()->resolve($controller, 'show', $this->createStub(ServerRequestInterface::class), [
            'id' => 'abc',
        ]);

        static::assertSame(['abc'], $args);
    }

    public function testUnionRouteParameterIsCoercedToTheFirstBuiltinMemberItFits(): void
    {
        $controller = new class {
            public function show(int|float $id): void {}
        };
        $request = $this->createStub(ServerRequestInterface::class);

        static::assertSame([5], $this->resolver()->resolve($controller, 'show', $request, ['id' => '5']));
        static::assertSame([2.5], $this->resolver()->resolve($controller, 'show', $request, ['id' => '2.5']));
    }

    /** PHP reports the members of a union in its own order, so the order tried is the coercer's: int, float, bool. */
    public function testTheOrderAUnionIsWrittenInDoesNotChangeTheCoercion(): void
    {
        $controller = new class {
            public function show(bool|int $id): void {}

            public function rate(bool|float $id): void {}
        };
        $request = $this->createStub(ServerRequestInterface::class);

        static::assertSame([1], $this->resolver()->resolve($controller, 'show', $request, ['id' => '1']));
        static::assertSame([true], $this->resolver()->resolve($controller, 'show', $request, ['id' => 'true']));
        static::assertSame([1.0], $this->resolver()->resolve($controller, 'rate', $request, ['id' => '1']));
    }

    public function testUnionRouteParameterFittingNoMemberIsAFieldLevelViolation(): void
    {
        $controller = new class {
            public function show(int|bool $id): void {}
        };

        try {
            $this->resolver()->resolve($controller, 'show', $this->createStub(ServerRequestInterface::class), [
                'id' => 'abc',
            ]);
            static::fail('Expected ValidationException');
        } catch (ValidationException $e) {
            static::assertSame('id', $e->getField());
            static::assertSame(422, $e->getCode());
            static::assertStringContainsString('must be of type', $e->getMessage());
        }
    }

    public function testUnionRouteParameterWithOnlyClassMembersKeepsTheRawValue(): void
    {
        $controller = new class {
            public function show(stdClass|ArrayObject $id): void {}
        };

        $args = $this->resolver()->resolve($controller, 'show', $this->createStub(ServerRequestInterface::class), [
            'id' => '7',
        ]);

        static::assertSame(['7'], $args);
    }

    public function testUntypedRouteParameterKeepsTheRawValue(): void
    {
        $controller = new class {
            /** @param string $id */
            public function show($id): void {}
        };

        $args = $this->resolver()->resolve($controller, 'show', $this->createStub(ServerRequestInterface::class), [
            'id' => 'x',
        ]);

        static::assertSame(['x'], $args);
    }

    public function testNonScalarRouteValueFitsNoCoercibleMember(): void
    {
        $controller = new class {
            public function show(int|bool $id): void {}
        };

        $this->expectException(ValidationException::class);
        $this->resolver()->resolve($controller, 'show', $this->createStub(ServerRequestInterface::class), [
            'id' => ['nested'],
        ]);
    }

    public function testUnionParameterReceivesTheRequest(): void
    {
        $controller = new class {
            public function show(ServerRequestInterface|stdClass $request): void {}
        };
        $request = $this->createStub(ServerRequestInterface::class);

        static::assertSame([$request], $this->resolver()->resolve($controller, 'show', $request, []));
    }

    public function testUnionParameterReceivesTheFirstMemberTheContainerHolds(): void
    {
        $service = new ArrayObject();
        $container = $this->createMock(ContainerInterface::class);
        $container->method('has')->willReturnCallback(static fn(string $id): bool => $id === ArrayObject::class);
        $container->method('get')->with(ArrayObject::class)->willReturn($service);

        $controller = new class {
            public function show(stdClass|ArrayObject $dependency): void {}
        };

        $args = $this->resolver($container)->resolve(
            $controller,
            'show',
            $this->createStub(ServerRequestInterface::class),
            [],
        );

        static::assertSame([$service], $args);
    }

    public function testNullableUnionParameterFallsBackToNull(): void
    {
        $container = $this->createMock(ContainerInterface::class);
        $container->method('has')->willReturn(false);

        $controller = new class {
            public function show(stdClass|ArrayObject|null $dependency): void {}
        };

        $args = $this->resolver($container)->resolve(
            $controller,
            'show',
            $this->createStub(ServerRequestInterface::class),
            [],
        );

        static::assertSame([null], $args);
    }

    public function testIntersectionParameterFallsBackToItsDefault(): void
    {
        $controller = new class {
            public function show((Traversable&Countable)|null $items = null): void {}

            public function list(Traversable&Countable $items): void {}
        };
        $request = $this->createStub(ServerRequestInterface::class);

        static::assertSame([null], $this->resolver()->resolve($controller, 'show', $request, []));

        $this->expectException(ControllerDispatchException::class);
        $this->expectExceptionMessage('Argument "$items"');
        $this->resolver()->resolve($controller, 'list', $request, []);
    }
}
