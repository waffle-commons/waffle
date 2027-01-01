<?php

declare(strict_types=1);

namespace Waffle\Event\Listener;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;
use Waffle\Commons\Contracts\Reactive\BroadcastBufferInterface;
use Waffle\Commons\Contracts\Reactive\BroadcastTransportInterface;
use Waffle\Event\TerminateEvent;

/**
 * Finish-request flush of buffered broadcast mutations (REACTIVE-01).
 *
 * Subscribed to {@see TerminateEvent}, which fires after the response has been
 * emitted but before the kernel resets request-scoped services. It drains the
 * request's {@see BroadcastBufferInterface} and publishes every recorded mutation
 * through the {@see BroadcastTransportInterface} (SSE / Mercure) — keeping the
 * real-time side effects observable and out of the property-assignment hot path.
 *
 * Register it BEFORE the diagnostics listener so the cheap, latency-sensitive
 * push runs first; the buffer also resets itself defensively, so a skipped
 * terminate (non-terminable kernel, early exit) never leaks mutations into the
 * next request.
 *
 * Defensive teardown, as in {@see DeferredTaskFlushListener}: a transport or sink
 * that throws is logged and swallowed. The response is already emitted, so a
 * throwable escaping here cannot reach the client; it would only stop the
 * terminate dispatch and skip the listeners after this one.
 *
 * @deprecated since 0.1.0-beta8: the no-go verdict of 2026-12-05 (SPK-02); a hub-tested design returns in 1.1, until
 *             then dispatch an explicit event; removed in 1.0.0-RC1
 */
final readonly class BroadcastFlushListener
{
    public function __construct(
        private BroadcastBufferInterface $buffer,
        private BroadcastTransportInterface $transport,
        private LoggerInterface $logger = new NullLogger(),
    ) {}

    public function __invoke(TerminateEvent $event): void
    {
        $records = $this->buffer->drain();
        if ($records === []) {
            return;
        }

        try {
            $this->transport->pushBatch($records);
        } catch (Throwable $e) {
            // Never let finish-request teardown break terminate(); the buffer is drained.
            $this->logger->error('Broadcast flush failed during finish-request teardown; mutations were dropped.', [
                'exception' => $e::class,
                'error' => $e->getMessage(),
                'mutations' => count($records),
            ]);
        }
    }
}
