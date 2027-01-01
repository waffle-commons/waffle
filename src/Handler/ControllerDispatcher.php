<?php

declare(strict_types=1);

namespace Waffle\Handler;

use IgorPhp\IgorBundle\Attribute\WorkerSafe;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Waffle\Commons\Contracts\Constant\Constant;
use Waffle\Commons\Contracts\Container\ContainerInterface;
use Waffle\Commons\Contracts\EventDispatcher\EventDispatcherInterface;
use Waffle\Commons\Contracts\Handler\ArgumentResolverInterface;
use Waffle\Commons\Contracts\Handler\ResponseConverterInterface;
use Waffle\Commons\Contracts\Handler\ResponseFactoryAwareInterface;
use Waffle\Commons\Contracts\Serializer\DtoSerializerInterface;
use Waffle\Event\ControllerArgumentsResolvedEvent;
use Waffle\Exception\ControllerDispatchException;

/**
 * The terminal handler of the framework.
 * It executes the controller identified by the request attributes.
 *
 * Leftover-purge §3: the dispatcher never instantiates its own dependencies.
 * The `ArgumentResolverInterface` is now required at construction time; callers
 * (AppKernelFactory + AbstractKernel default-handler registration) resolve it
 * from the container.
 */
final readonly class ControllerDispatcher implements RequestHandlerInterface
{
    /**
     * @param DtoSerializerInterface|null $serializer The serializer (API-02) the default response converter writes
     *                                                returned `#[Dto]` objects with, when the application registers
     *                                                one.
     */
    public function __construct(
        private ContainerInterface $container,
        private ?EventDispatcherInterface $dispatcher,
        private ArgumentResolverInterface $argumentResolver,
        private ?ResponseConverterInterface $responseConverter = null,
        private ?DtoSerializerInterface $serializer = null,
    ) {}

    /**
     * @throws \JsonException
     */
    #[\Override]
    #[WorkerSafe(
        reason: 're-injects the same boot-time PSR-17 factory on every dispatch (idempotent); AbstractController::setResponseFactory is itself #[WorkerSafe]',
    )]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $classname = $request->getAttribute(Constant::ATTR_CLASSNAME);
        $method = $request->getAttribute(Constant::ATTR_METHOD);
        if (!$classname || !$method) {
            $attrs = var_export($request->getAttributes(), true);
            throw new ControllerDispatchException('Pipeline Error: No controller defined in request attributes. Did the RoutingMiddleware run? Attributes: '
            . $attrs);
        }

        if (!is_string($classname) || !is_string($method)) {
            throw new ControllerDispatchException('Pipeline Error: Invalid controller attributes.');
        }

        // 3. Resolve the controller from the container. `has()` already answers
        //    true for any existing class, so an id it rejects is neither a class nor
        //    a definition: a dispatcher error, never a request-time registration.
        if (!$this->container->has($classname)) {
            throw new ControllerDispatchException(sprintf(
                'Dispatcher Error: Controller "%s" is not registered and is not a class.',
                $classname,
            ));
        }

        $controller = $this->container->get($classname);

        // ARCH-05: inject the PSR-17 factory only into controllers that declare
        // the need through the formal ResponseFactoryAwareInterface contract —
        // an explicit interface check, never a loose method_exists() heuristic.
        if (
            $controller instanceof ResponseFactoryAwareInterface
            && $this->container->has(ResponseFactoryInterface::class)
        ) {
            $factory = $this->container->get(ResponseFactoryInterface::class);
            if ($factory instanceof ResponseFactoryInterface) {
                $controller->setResponseFactory($factory);
            }
        }

        // 4. Check Callable
        if (!method_exists($controller, $method)) {
            throw new ControllerDispatchException(sprintf(
                'Dispatcher Error: Method "%s" not found in "%s".',
                $method,
                $classname,
            ));
        }

        // 5. Resolve Arguments (Auto-wiring for Controller Methods) via the
        // injected ArgumentResolverInterface — no in-handler instantiation.
        $args = $this->argumentResolver->resolve($controller, $method, $request, self::routeParams($request));

        // 5b. Dispatch ControllerArgumentsResolvedEvent
        if ($this->dispatcher !== null) {
            $event = new ControllerArgumentsResolvedEvent($request, $classname, $method, $args);
            $event = $this->dispatcher->dispatch($event);
            if ($event instanceof ControllerArgumentsResolvedEvent) {
                $args = $event->arguments;
            }
        }

        // 6. Execute via a bound callable rather than a string member selector.
        // The method_exists() guard above proves the [object, method] pair is
        // callable, so the array-callable form keeps the dynamic dispatch typed
        // and lint-clean (no string-member-selector suppression).
        /** @var callable $action */
        $action = [$controller, $method];
        $result = $action(...$args);

        // 7. Auto-Response Conversion
        if ($result instanceof ResponseInterface) {
            return $result;
        }

        // A resource, open or closed, is no value a response can carry: refused before any converter sees it, at
        // the top level and in an array's first level, the depth the converter's contract types.
        if (is_array($result)) {
            $result = UntypedValues::narrow($result, sprintf('The result of "%s::%s"', $controller::class, $method));
        } elseif ($result !== null && !is_scalar($result) && !is_object($result)) {
            throw new ControllerDispatchException(sprintf(
                'Controller Error: Method "%s::%s" returned a %s, which no response can carry.',
                $controller::class,
                $method,
                get_debug_type($result),
            ));
        }

        if ($this->responseConverter !== null) {
            return $this->responseConverter->convert($result);
        }

        // No converter injected: build the framework default from the container's
        // PSR-17 factory. ControllerResponseConverter is a stateless `final
        // readonly` value object, so on-demand construction is worker-safe — not a
        // service-locator call for a stateful dependency. This stays in handle()
        // (rather than the constructor) because the default-handler path has no
        // guaranteed ResponseFactory until the app wires one.
        if ($this->container->has(ResponseFactoryInterface::class)) {
            /** @var ResponseFactoryInterface $factory */
            $factory = $this->container->get(ResponseFactoryInterface::class);
            $converter = new ControllerResponseConverter($factory, serializer: $this->serializer);
            return $converter->convert($result);
        }

        throw new ControllerDispatchException(sprintf(
            'Controller Error: Method "%s::%s" returned "%s", but no conversion strategy matched.',
            $controller::class,
            $method,
            get_debug_type($result),
        ));
    }

    /**
     * The matched route's path values (`_params`), by parameter name: the router stores strings (D-103).
     *
     * @return array<string, string>
     *
     * @throws ControllerDispatchException When the attribute is not a map of strings.
     */
    private static function routeParams(ServerRequestInterface $request): array
    {
        $params = $request->getAttribute(Constant::ATTR_PARAMS, []);
        if (!is_array($params)) {
            throw new ControllerDispatchException('Pipeline Error: Invalid route parameters.');
        }

        $routeParams = [];
        foreach ($params as $name => $value) {
            if (!is_string($name) || !is_string($value)) {
                throw new ControllerDispatchException(sprintf('Pipeline Error: Invalid route parameter "%s".', $name));
            }

            $routeParams[$name] = $value;
        }

        return $routeParams;
    }
}
