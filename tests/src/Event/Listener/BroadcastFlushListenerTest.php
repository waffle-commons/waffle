<?php

declare(strict_types=1);

namespace WaffleTests\Event\Listener;

use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Waffle\Commons\Contracts\Reactive\BroadcastTransportInterface;
use Waffle\Commons\Contracts\Reactive\MutationRecord;
use Waffle\Event\Listener\BroadcastFlushListener;
use Waffle\Event\TerminateEvent;
use Waffle\Reactive\RequestBroadcastBuffer;
use WaffleTests\AbstractTestCase as TestCase;
use WaffleTests\Helper\RecordingLogger;

/** @deprecated since 0.1.0-beta8: tests a deprecated symbol (B15); removed with it in 1.0.0-RC1 */
#[CoversClass(BroadcastFlushListener::class)]
final class BroadcastFlushListenerTest extends TestCase
{
    public function testFlushPushesEveryBufferedMutation(): void
    {
        $buffer = new RequestBroadcastBuffer();
        $buffer->record(new MutationRecord('orders', 'App\\Order', 'status', 'paid'));
        $buffer->record(new MutationRecord('orders', 'App\\Order', 'total', 42));

        $pushed = [];
        $transport = $this->capturingTransport($pushed);

        new BroadcastFlushListener($buffer, $transport)($this->terminateEvent());

        static::assertCount(2, $pushed);
        // Buffer was drained.
        static::assertSame([], $buffer->drain());
    }

    public function testFlushIsANoOpWhenNothingWasBuffered(): void
    {
        $buffer = new RequestBroadcastBuffer();
        $pushed = [];
        $transport = $this->capturingTransport($pushed);

        new BroadcastFlushListener($buffer, $transport)($this->terminateEvent());

        static::assertSame([], $pushed);
    }

    public function testAThrowingTransportIsLoggedAndNeverEscapesTerminate(): void
    {
        // S-A10-06: a failing sink must not stop the terminate dispatch (deferred
        // tasks and the orphaned-connection check run after this listener).
        $buffer = new RequestBroadcastBuffer();
        $buffer->record(new MutationRecord('orders', 'App\\Order', 'status', 'paid'));

        $transport = new class implements BroadcastTransportInterface {
            #[\Override]
            public function push(MutationRecord $record): void
            {
                throw new \RuntimeException('sink down');
            }

            #[\Override]
            public function pushBatch(array $records): void
            {
                throw new \RuntimeException('sink down');
            }
        };
        $logger = new RecordingLogger();

        new BroadcastFlushListener($buffer, $transport, $logger)($this->terminateEvent());

        static::assertCount(1, $logger->records);
        static::assertSame('error', $logger->records[0]['level']);
        static::assertSame(\RuntimeException::class, $logger->records[0]['context']['exception'] ?? null);
        static::assertSame([], $buffer->drain(), 'the buffer stays drained');
    }

    /**
     * @param list<MutationRecord> $sink
     */
    private function capturingTransport(array &$sink): BroadcastTransportInterface
    {
        return new class($sink) implements BroadcastTransportInterface {
            /**
             * @param list<MutationRecord> $sink
             */
            public function __construct(
                private array &$sink,
            ) {}

            #[\Override]
            public function push(MutationRecord $record): void
            {
                $this->sink[] = $record;
            }

            #[\Override]
            public function pushBatch(array $records): void
            {
                foreach ($records as $record) {
                    $this->push($record);
                }
            }
        };
    }

    private function terminateEvent(): TerminateEvent
    {
        return new TerminateEvent(
            $this->createStub(ServerRequestInterface::class),
            $this->createStub(ResponseInterface::class),
        );
    }
}
