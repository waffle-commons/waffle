<?php

declare(strict_types=1);

namespace Waffle\Handler;

use IgorPhp\IgorBundle\Attribute\WorkerSafe;
use JsonException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Waffle\Commons\Contracts\Handler\ResponseConverterInterface;
use Waffle\Commons\Contracts\Serializer\DtoSerializerInterface;
use Waffle\Commons\Contracts\Telemetry\Enum\SpanKind;
use Waffle\Commons\Contracts\Telemetry\NullTracer;
use Waffle\Commons\Contracts\Telemetry\TracerInterface;
use Waffle\Exception\ControllerDispatchException;

final readonly class ControllerResponseConverter implements ResponseConverterInterface
{
    /**
     * @param string $stringResponseCsp Content-Security-Policy applied to controller
     *                                  returns of type `string` (text/html responses).
     *                                  This is defense-in-depth only: it narrows what an
     *                                  already-injected payload could still do (no inline
     *                                  script execution, no form-action/meta-refresh
     *                                  redirection, no base-uri hijack). It was never
     *                                  sufficient alone against markup injection — the
     *                                  actual prevention is the `htmlspecialchars()`
     *                                  escaping applied to every bare `string` return (see
     *                                  {@see convertResult()}); a controller that
     *                                  deliberately wants unescaped HTML must opt out with
     *                                  {@see RawHtml}.
     */
    public function __construct(
        private ResponseFactoryInterface $factory,
        private string $stringResponseCsp = "default-src 'self'; form-action 'self'; base-uri 'self'",
        private TracerInterface $tracer = new NullTracer(),
        private ?DtoSerializerInterface $serializer = null,
    ) {}

    /**
     * @param int|float|string|bool|array<array-key, string|int|float|bool|array|object|null>|object|null $result
     *
     * @throws JsonException
     */
    #[\Override]
    #[WorkerSafe(
        reason: 'per-call span from the injected tracer, ended in finally; attributes and status go to that span only, nothing survives the call',
    )]
    public function convert(int|float|string|bool|array|object|null $result): ResponseInterface
    {
        $span = $this->tracer->startSpan('waffle.response.convert', SpanKind::Internal);

        try {
            // Only an object, an array, a string or null has a conversion strategy: an int, a float or a bool is
            // refused here, so the strategies below take a declared type. A resource never arrives: the
            // contract's type leaves it out, and the dispatcher refuses one first.
            if (!is_object($result) && !is_array($result) && !is_string($result) && $result !== null) {
                throw $this->unconvertible(get_debug_type($result));
            }

            $response = $this->convertResult($result);
            $span->setAttribute('http.response.status_code', $response->getStatusCode());

            return $response;
        } finally {
            $span->end();
        }
    }

    /**
     * The conversion strategies, for a value {@see convert()} let through. An array is encoded as it stands, so
     * `json_encode()`, not a declared element type, decides what its elements may be.
     *
     * @throws JsonException
     */
    private function convertResult(array|object|string|null $result): ResponseInterface
    {
        if ($result instanceof ResponseInterface) {
            return $result;
        }

        if ($result === null) {
            return $this->factory->createResponse(204);
        }

        // A returned `#[Dto]` is written by the serializer (API-02): its readable
        // properties, exactly as the OpenAPI document describes them.
        if ($this->serializer !== null && is_object($result) && $this->serializer->supports($result::class)) {
            $response = $this->factory->createResponse(200)->withHeader('Content-Type', 'application/json');
            $response->getBody()->write($this->serializer->serialize($result));
            return $response;
        }

        if (is_array($result) || $result instanceof \JsonSerializable) {
            $response = $this->factory->createResponse(200)->withHeader('Content-Type', 'application/json');
            $response->getBody()->write(json_encode($result, JSON_THROW_ON_ERROR));
            return $response;
        }

        if ($result instanceof RawHtml) {
            // Explicit opt-out: the controller vouches for this markup, so it is
            // written verbatim — same CSP/nosniff floor as the escaped path below.
            return $this->htmlResponse($result->html);
        }

        if (is_string($result)) {
            // A bare `string` return is the common case of a controller echoing back
            // request-influenced text, so it is escaped by default — this is what
            // actually prevents markup injection. Controllers that deliberately want
            // unescaped HTML must opt in via RawHtml above.
            return $this->htmlResponse(htmlspecialchars($result, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
        }

        throw $this->unconvertible(get_debug_type($result));
    }

    /**
     * The error for a controller return that no strategy converts, named by its debug type.
     */
    private function unconvertible(string $type): ControllerDispatchException
    {
        return new ControllerDispatchException(sprintf(
            'Controller Error: Returned "%s", but no conversion strategy matched.',
            $type,
        ));
    }

    /**
     * Builds the `text/html` response shared by the escaped-string and RawHtml
     * paths: strict CSP + nosniff floor (defense-in-depth, not a substitute for
     * escaping — see the constructor docblock), `withAddedHeader` so any upstream
     * middleware's stricter policy is preserved verbatim.
     */
    private function htmlResponse(string $html): ResponseInterface
    {
        $response = $this->factory
            ->createResponse(200)
            ->withHeader('Content-Type', 'text/html')
            ->withAddedHeader('Content-Security-Policy', $this->stringResponseCsp)
            ->withAddedHeader('X-Content-Type-Options', 'nosniff');
        $response->getBody()->write($html);
        return $response;
    }
}
