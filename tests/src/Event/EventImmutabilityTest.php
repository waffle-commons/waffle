<?php

declare(strict_types=1);

namespace WaffleTests\Event;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Waffle\Event\ControllerArgumentsResolvedEvent;
use Waffle\Event\RequestReceivedEvent;
use Waffle\Event\ResponseGeneratedEvent;
use Waffle\Event\TerminateEvent;

/**
 * The lifecycle events are value objects: `final readonly` classes (M-kernel-06).
 */
#[CoversClass(RequestReceivedEvent::class)]
#[CoversClass(ResponseGeneratedEvent::class)]
#[CoversClass(ControllerArgumentsResolvedEvent::class)]
#[CoversClass(TerminateEvent::class)]
final class EventImmutabilityTest extends TestCase
{
    /**
     * @return iterable<string, array{class-string}>
     */
    public static function events(): iterable
    {
        yield 'request received' => [RequestReceivedEvent::class];
        yield 'response generated' => [ResponseGeneratedEvent::class];
        yield 'controller arguments resolved' => [ControllerArgumentsResolvedEvent::class];
        yield 'terminate' => [TerminateEvent::class];
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('events')]
    public function testEventIsAFinalReadonlyClass(string $class): void
    {
        $reflection = new ReflectionClass($class);

        static::assertTrue($reflection->isFinal());
        static::assertTrue($reflection->isReadOnly());
    }
}
