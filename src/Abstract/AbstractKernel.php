<?php

declare(strict_types=1);

namespace Waffle\Abstract;

use IgorPhp\IgorBundle\Attribute\WorkerSafe;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;
use Waffle\Commons\Contracts\Config\ConfigInterface;
use Waffle\Commons\Contracts\Config\Exception\InvalidConfigurationExceptionInterface;
use Waffle\Commons\Contracts\Constant\Constant;
use Waffle\Commons\Contracts\Container\ContainerInterface;
use Waffle\Commons\Contracts\Container\LockableContainerInterface;
use Waffle\Commons\Contracts\Core\KernelInterface;
use Waffle\Commons\Contracts\Core\TerminableInterface;
use Waffle\Commons\Contracts\EventDispatcher\EventDispatcherInterface;
use Waffle\Commons\Contracts\Pipeline\MiddlewareStackInterface;
use Waffle\Commons\Contracts\Security\SecurityInterface;
use Waffle\Commons\Contracts\Service\ResettableInterface;
use Waffle\Core\System;
use Waffle\Event\RequestReceivedEvent;
use Waffle\Event\ResponseGeneratedEvent;
use Waffle\Event\TerminateEvent;
use Waffle\Exception\Container\ContainerException;
use Waffle\Exception\InvalidConfigurationException;
use Waffle\Exception\WaffleException;
use Waffle\Factory\CompiledContainerLoader;
use Waffle\Factory\ContainerFactory;
use Waffle\Factory\DefaultTerminalHandlerFactory;

/**
 * Base HTTP kernel: turns a PSR-7 request into a PSR-7 response and exposes the
 * framework's request lifecycle as three optional, dispatcher-gated hooks.
 *
 * Lifecycle (per request, in order):
 *  1. boot() + configure() — once per worker; wires the container, middleware
 *     stack and default terminal handler.
 *  2. {@see RequestReceivedEvent} — dispatched before the PSR-15 pipeline runs.
 *     A listener may return the event carrying a replaced `request`, which the
 *     kernel then uses for the remainder of the request.
 *  3. The PSR-15 middleware pipeline executes, terminating in the
 *     RequestHandlerInterface resolved from the container.
 *  4. {@see ResponseGeneratedEvent} — dispatched after the pipeline. A listener
 *     may return the event carrying a replaced `response`, which becomes the
 *     kernel's return value.
 *  5. {@see TerminateEvent} — dispatched by terminate() after the response has
 *     been emitted, for deferred/async work (independent of the PSR-15 stack).
 *
 * Every hook is a no-op when no EventDispatcher is set (the default), so the
 * lifecycle imposes zero cost on apps that never subscribe to it. The event
 * objects live in this component (Waffle\Event\*) by design — they are
 * framework-internal lifecycle signals, not part of the cross-component
 * contracts surface.
 *
 * ARCH-03: every required collaborator is injected at construction (mandatory
 * constructor parameters), so a half-built kernel is unrepresentable. The previous
 * nullable fields + `set*()` setters + `validateState()` temporal-coupling
 * machinery are gone.
 */
abstract class AbstractKernel implements KernelInterface, TerminableInterface
{
    protected string $environment = Constant::ENV_PROD;

    protected bool $booted = false;

    protected(set) ?System $system = null;

    protected ?EventDispatcherInterface $dispatcher = null;

    public function __construct(
        public protected(set) ConfigInterface $config,
        public protected(set) ContainerInterface $container,
        protected SecurityInterface $security,
        protected(set) MiddlewareStackInterface $middlewareStack,
        protected LoggerInterface $logger = new NullLogger(),
    ) {}

    /**
     * Optionally wire the lifecycle event dispatcher — the ONE optional
     * collaborator (the kernel's hooks no-op without it). Kept as a boot-time
     * setter so the required-collaborator constructor stays within the 5-parameter
     * bound; a missing dispatcher never leaves the kernel half-built (ARCH-03).
     */
    #[WorkerSafe(
        scope: 'boot-time',
        reason: 'optional dispatcher wired once before requests; persists for the worker lifetime',
    )]
    public function setEventDispatcher(EventDispatcherInterface $dispatcher): void
    {
        $this->dispatcher = $dispatcher;
    }

    /**
     * {@inheritdoc}
     * @throws WaffleException|ContainerException
     */
    #[\Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        // PERFORMANCE: Only initialize if not already booted
        if (!$this->booted) {
            $this->boot()->configure();
        }

        // Dispatch RequestReceivedEvent (allows pre-pipeline modification)
        $requestReceivedEvent = new RequestReceivedEvent($request);
        $requestReceivedEvent = $this->dispatch($requestReceivedEvent);
        if ($requestReceivedEvent instanceof RequestReceivedEvent) {
            $request = $requestReceivedEvent->request;
        }

        // Beta-1 hardening (Roadmap §1.1 — Découplage du Kernel): the terminal
        // handler comes exclusively from the container under PSR-15's
        // RequestHandlerInterface. configure() registers a ControllerDispatcher
        // by default; downstream apps swap it by pre-registering their own
        // handler before configure() runs.
        $fallbackHandler = $this->container->get(RequestHandlerInterface::class);
        if (!$fallbackHandler instanceof RequestHandlerInterface) {
            $message = 'Kernel Error: container returned a non-RequestHandlerInterface instance for the terminal handler.';
            $this->logger->critical($message, [
                'exception' => static::class,
                'method' => $request->getMethod(),
                'code' => 500,
            ]);

            // The code is the HTTP status the ErrorHandler emits.
            throw new ContainerException($message, 500);
        }

        $response = $this->middlewareStack->createHandler($fallbackHandler)->handle($request);

        // Dispatch ResponseGeneratedEvent (allows post-pipeline modification)
        $responseGeneratedEvent = new ResponseGeneratedEvent($response);
        $responseGeneratedEvent = $this->dispatch($responseGeneratedEvent);
        if ($responseGeneratedEvent instanceof ResponseGeneratedEvent) {
            $response = $responseGeneratedEvent->response;
        }

        return $response;
    }

    /**
     * Dispatches a terminate event for heavy async tasks after response emission.
     * Call this from Runtime after emit() and before reset().
     */
    #[\Override]
    public function terminate(ServerRequestInterface $request, ResponseInterface $response): void
    {
        if ($this->dispatcher === null) {
            return;
        }

        $this->dispatch(new TerminateEvent($request, $response));
    }

    /**
     * Dispatches an event through the event dispatcher if available.
     *
     * @template T of object
     * @param T $event
     * @return T
     */
    protected function dispatch(object $event): object
    {
        if ($this->dispatcher === null) {
            return $event;
        }

        return $this->dispatcher->dispatch($event);
    }

    /**
     * {@inheritdoc}
     *
     * The environment is the `waffle.env` configuration key, else the `APP_ENV` process
     * variable, else `prod` (GW-KERNEL-ENV). The template apps fill the key from `APP_ENV`
     * through the environment registry, so a value from `.env` reaches the kernel as it
     * reaches the application's factories. The `APP_ENV` fallback stays through 1.x.
     *
     * @throws InvalidConfigurationExceptionInterface When `waffle.env` holds a value that is not a string.
     */
    #[\Override]
    #[WorkerSafe(
        scope: 'boot-time',
        reason: 'one-time environment read (waffle.env, then APP_ENV); persists for the worker lifetime, not per request',
    )]
    public function boot(): static
    {
        if ($this->booted) {
            return $this;
        }

        // Beta-1 hardening: read the environment without mutating global state (the
        // prior `putenv($appEnv)` was both a latent bug — missing '=' sentinel — and a
        // worker-mode safety hazard).
        $environment = $this->config->getString(key: 'waffle.env');
        if ($environment === null || $environment === '') {
            $envVar = getenv(Constant::APP_ENV);
            $environment = is_string($envVar) && $envVar !== '' ? $envVar : Constant::ENV_PROD;
        }
        $this->environment = $environment;

        return $this;
    }

    /**
     * {@inheritdoc}
     * @throws WaffleException|InvalidConfigurationException
     * @throws ContainerException When the container cannot be locked (it does not implement
     *                            LockableContainerInterface, D-076/D-081).
     */
    #[\Override]
    #[WorkerSafe(
        scope: 'boot-time',
        reason: 'one-time boot wiring guarded by $booted; persists for the worker lifetime',
    )]
    public function configure(): void
    {
        if ($this->booted) {
            return;
        }

        $root = $this->applicationRoot();

        $containerFactory = new ContainerFactory();
        $services = $this->config->getString(key: 'waffle.paths.services');
        if (is_string($services)) {
            $containerFactory->create(container: $this->container, directory: $root . DIRECTORY_SEPARATOR . $services);
        }
        $controllers = $this->config->getString(key: 'waffle.paths.controllers');
        if (is_string($controllers)) {
            $containerFactory->create(
                container: $this->container,
                directory: $root . DIRECTORY_SEPARATOR . $controllers,
            );
        }

        $this->system = new System(security: $this->security)->boot(kernel: $this);

        $this->registerDefaultTerminalHandler();

        // Lock the container to prevent service override after boot. A container that cannot be locked would
        // stay open to registration for the worker's lifetime: refuse it (D-076, D-081).
        if (!$this->container instanceof LockableContainerInterface) {
            throw new ContainerException(sprintf(
                'The kernel container (%s) must implement %s: it is locked once configured.',
                $this->container::class,
                LockableContainerInterface::class,
            ));
        }
        $this->container->lock();

        // AOT-01 fast path, deprecated since 0.1.0-beta8 and removed in 1.0.0-RC1:
        // when WAFFLE_AOT=1 and a compiled artifact exists and loads cleanly, swap in
        // the compiled container (which composes the just-locked runtime container).
        // On any miss the loader returns the runtime container UNCHANGED (RFC-019
        // mandatory fallback), so the default dev path is entirely unaffected.
        // S-A08-02: `waffle.paths.compiled_container` (absolute, or relative to the
        // application root) points the loader at an artifact compiled at image build
        // into a directory the worker cannot write; outside dev and test the loader
        // refuses an artifact the worker can write.
        $artifact =
            $this->config->getString(key: 'waffle.paths.compiled_container')
            ?? CompiledContainerLoader::DEFAULT_ARTIFACT;
        $this->container = new CompiledContainerLoader(
            artifactPath: str_starts_with($artifact, DIRECTORY_SEPARATOR)
                ? $artifact
                : $root . DIRECTORY_SEPARATOR . $artifact,
            logger: $this->logger,
            requireWriteProtected: !in_array($this->environment, [Constant::ENV_DEV, Constant::ENV_TEST], true),
        )->load($this->container);

        $this->booted = true;
    }

    /**
     * Registers the default terminal PSR-15 handler in the container under
     * `RequestHandlerInterface`. Idempotent: pre-registered handlers (e.g. an
     * app supplying its own dispatcher) win — only the empty-slot case is
     * filled here.
     *
     * Called from {@see self::configure()} during the normal boot path. Test
     * fixtures that override `configure()` to bypass the standard setup must
     * call this method themselves, otherwise {@see self::handle()} cannot
     * resolve the terminal handler.
     */
    protected function registerDefaultTerminalHandler(): void
    {
        // Apps own the wiring; the kernel only fills the empty-slot case.
        new DefaultTerminalHandlerFactory($this->container, $this->dispatcher)->register();
    }

    /**
     * The application root: the `waffle.paths.root` configuration value, else the
     * `APP_ROOT` constant the front controller defines.
     *
     * @throws InvalidConfigurationException when neither yields a non-empty path
     */
    private function applicationRoot(): string
    {
        $root =
            $this->config->getString(key: 'waffle.paths.root') ?? (defined('APP_ROOT') ? constant('APP_ROOT') : null);
        if (!is_string($root) || $root === '') {
            throw new InvalidConfigurationException(
                'Kernel Error: no application root; set "waffle.paths.root" or define APP_ROOT.',
            );
        }

        return $root;
    }

    /**
     * {@inheritdoc}
     *
     * Each step runs in isolation: a throwing container reset never skips the
     * logger drain (its state would survive into the next request on a resident
     * worker). The first failure is rethrown once every step has run.
     *
     * @throws Throwable The first exception a reset step threw.
     */
    #[\Override]
    public function reset(): void
    {
        $failure = null;

        try {
            $this->container->reset();
        } catch (Throwable $exception) {
            $failure = $exception;
        }

        // Drain any buffered logger so log entries never bleed across requests in
        // worker mode. Decoupled: only loggers that opt into ResettableInterface.
        if ($this->logger instanceof ResettableInterface) {
            try {
                $this->logger->reset();
            } catch (Throwable $exception) {
                $failure ??= $exception;
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }
}
