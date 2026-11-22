<?php

declare(strict_types=1);

namespace WaffleTests\Factory;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Waffle\Factory\ContainerFactory;

/**
 * The boot-time class scanner holds no mutable state: a `final readonly` class (M-kernel-06).
 */
#[CoversClass(ContainerFactory::class)]
final class ContainerFactoryImmutabilityTest extends TestCase
{
    public function testItIsAFinalReadonlyClass(): void
    {
        $reflection = new ReflectionClass(ContainerFactory::class);

        static::assertTrue($reflection->isFinal(), 'ContainerFactory must be final.');
        static::assertTrue($reflection->isReadOnly(), 'ContainerFactory must be a readonly class.');
    }

    public function testItKeepsItsDefaultConstructor(): void
    {
        $constructor = new ReflectionClass(ContainerFactory::class)->getConstructor();

        static::assertNotNull($constructor);
        static::assertSame(0, $constructor->getNumberOfRequiredParameters());
    }
}
