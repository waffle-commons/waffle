# Changelog — waffle-commons/waffle

All notable changes to this component are documented in this file.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and the project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).
Released in lockstep with the Waffle Commons umbrella tag.

## [Unreleased]

### Deprecated
- `Factory\CompiledContainerLoader` and the `waffle.paths.compiled_container` key: the compiled container is retired (2026-12-28), and removed in 1.0.0-RC1. A compiled container still loads, with a warning that says so; one refused because the worker can write it is no longer told to compile it again. `WAFFLE_AOT=1` stays, for the compiled normalizers of the serializer; without a compiled container it no longer logs a warning at every worker start.
- `Exception\ValidationException`, waffle's copy of the framework's validation failure: throw utils' `Waffle\Commons\Utils\Exception\ValidationException` (the handlers now do) and catch contracts' `ValidationExceptionInterface`. Removed in 1.0.0-RC1 (D-101).
- `Exception\RouteNotFoundException` and `Exception\Container\NotFoundException`, which no framework code throws: catch contracts' `RouteNotFoundExceptionInterface` and `NotFoundExceptionInterface`. Removed in 1.0.0-RC1 (M-kernel-23).
- `Exception\WaffleException::serialize()`, with the native `#[\Deprecated]` attribute, so a call raises `E_USER_DEPRECATED`: use `getMessage()`, `getCode()` and `getPrevious()`. Removed in 1.0.0-RC1.
- The broadcast implementation, `Reactive\RequestBroadcastBuffer`, `Reactive\Sse\SseBroadcastTransport` and `Event\Listener\BroadcastFlushListener`: the no-go verdict of 2026-12-05 (SPK-02). A hub-tested design returns in 1.1; until then, dispatch an explicit event. Removed in 1.0.0-RC1.

### Security
- S-B1-02 (MEDIUM, queue).
- S-B1-07 (LOW, queue).
- S-B1-08 (LOW, queue).
- S-A08-02 (MEDIUM, waffle).
- S-A10-04 (LOW, waffle).
- S-A10-06 (LOW, waffle).
- S-W1-02 (MEDIUM, waffle).
- S-A03-04 (LOW, waffle).
- Second audit, S-A08-02 (MEDIUM, http).
- Second audit, S-A03-01 (MEDIUM, skeleton).

### Fixed
- `AbstractController::$responseFactory` carries `#[WorkerSafe]`, like its setter. A container now locks
  on every boot (D-076), and its dev-mode compliance scan (DIAG-02) reads the attribute on a class or a
  property, never on a method: it refused a controller registered as a shared container instance.
- A union- or intersection-typed controller parameter resolves (route value coerced to the first builtin member it fits, then the request, a `#[Dto]` or the first member service) instead of failing every request with an `Error` (M-kernel-12).
- `ControllerDispatcher` no longer registers an unknown controller id in the container at request time; it answers a dispatcher error naming the id (M-kernel-19).
- `AbstractKernel` reads the application root from `waffle.paths.root` (the `APP_ROOT` constant stays the fallback) and throws `InvalidConfigurationException` when neither is set, instead of an undefined-constant `Error`; it throws its terminal-handler `ContainerException` directly (M-kernel-21).
- `ContainerFactory` skips a non-PHP file in a services or controllers directory instead of failing the boot with a misleading "not found", parses only names ending in `.php`, and never registers the empty id for a class-less file (M-kernel-22).
- The README composes the kernel through its constructor, as the code has done since ARCH-03; it still showed the former setters.

### Changed
- The controller handlers throw the new `Exception\ControllerDispatchException` when a controller cannot run, or when no response can carry what it returned. It extends `RuntimeException`, which they threw before, and implements `WaffleExceptionInterface`: an existing catch keeps working, and the answer stays a 500.
- **The 0.1.0-beta8 kernel contracts (FRZ-01).** `AbstractKernel::configure()` locks its container through `LockableContainerInterface` and throws `ContainerException` when the container does not implement it, instead of skipping the lock (D-076, D-081). **Upgrade:** a container compiled by 0.1.0-beta7 declares `get(): mixed`, which beta8's `get(): object` turns into a fatal declaration error when the artefact loads, before any fallback can run: rebuild it with `container:compile` before deploying (D-074).
- `ControllerArgumentResolver::resolve()` takes the controller instance (`object`), reads the route's path values as `array<string, string>` and returns the contract's list of values. `ControllerDispatcher` narrows the `_params` attribute to that map and refuses anything else, and refuses an action result that is a resource, open or closed, at the top level or in an array's first level, before any converter sees it. `ControllerResponseConverter::convert()` takes the contract's value union instead of `mixed` (D-103, M-kernel-03). `ControllerArgumentsResolvedEvent::$arguments` carries the same list type, and `ReflectionService::newInstance()` the contract's template (D-154).
- `WaffleException` implements contracts' `WaffleExceptionInterface`, so every waffle exception sits under the framework's root marker (D-102).
- `AbstractSystem` no longer implements `System\SystemInterface`, which contracts deleted, and declares `boot()` itself (D-156).
- `AbstractKernel::boot()` takes the environment from the `waffle.env` configuration key, then from the `APP_ENV` process variable, then `prod` (GW-KERNEL-ENV). The template apps set the key from `APP_ENV` through the environment registry, so a value from `.env` now reaches the kernel as it reaches the application's factories; before, the kernel saw only the process environment and fell back to `prod`. The `APP_ENV` fallback stays through 1.x. A `waffle.env` value that is not a string refuses the boot with the configuration's `InvalidConfigurationExceptionInterface`.
- `ControllerArgumentResolver`, `DtoHydrator` and `RouteParameterCoercer` throw utils' `ValidationException` (code 422, as before) instead of waffle's deprecated copy (D-101).
- **Breaking:** requires PHP `^8.5.14` (was `^8.5`), the security release of December 2026.
- CI: TruffleHog v3.100.1 (pinned with its `version:` input), igor-php 0.11.0 (pinned for every step of the igor job), Composer 2.11.2 and the Codecov CLI v11.3.2, each a fixed release.
- Development dependencies: PHPUnit 12.5.45, psalm 6.21.4, igor-php `^0.11.0` and mago `^1.61`. `phpunit.xml` drops `cacheResult`, the PHPUnit 12.5 default.
- `composer igor` runs `scripts/igor-pinned.sh`: igor-php 0.11.0, the release pinned there, kept in `vendor/` after its first download.
- `composer mago` runs `scripts/mago-pinned.sh`: Mago 1.61.0, the release pinned there, checked against its SHA-256 before it runs, kept in `vendor/` after its first download.
- `igor.json`: `Psr\` is back among the safe namespaces, which igor's own defaults include.
- `ControllerArgumentResolver` delegates route-value coercion to `RouteParameterCoercer` and `#[Dto]` hydration to `DtoHydrator` (both internal, stateless), with no `mixed` in their signatures; behaviour and messages are unchanged (M-kernel-08, M-kernel-03).
- `AbstractKernel` delegates its default terminal-handler wiring to the internal `DefaultTerminalHandlerFactory`; `registerDefaultTerminalHandler()` keeps its signature (M-kernel-09).
- The four lifecycle events (`RequestReceivedEvent`, `ResponseGeneratedEvent`, `ControllerArgumentsResolvedEvent`, `TerminateEvent`) are `final readonly` classes; their properties read as before (M-kernel-06).
- `ContainerFactory` is a `final readonly` class; its constructor and `create()` are unchanged (M-kernel-06).
- `ControllerDispatcher` reads the controller and method request attributes through `Constant::ATTR_CLASSNAME` and `Constant::ATTR_METHOD`, the keys the routing middleware writes; the names are unchanged (M-kernel-18).
- `ControllerResponseConverter` checks a controller's return value once in `convert()`, so its private conversion strategies take a declared type instead of `mixed`; a value no strategy converts gets the same error as before (M-kernel-03).
- Without a serializer, a `#[Dto]` parameter answers a JSON body the request factory did not decode with its own status, through the new `Exception\UndecodedBodyException`: 400 when it is malformed or nests too deeply (it was a 422), 413 when it is too long.
- `RouteParameterCoercer` documents the order in which a union takes a route value, `int`, `float` then `bool`, and holds it itself: PHP reports the members in its own order, never the one the union was written in, so `bool|int` reads `1` as the integer, as before (M-kernel-03).

## [0.1.0-beta7] — 2026-11

**Theme: the serializer seam (API-02).**

### Added
- **The serializer seam (API-02).** When the application registers a
  `Contracts\Serializer\DtoSerializerInterface`, the framework uses it at the HTTP boundary:
  - `ControllerArgumentResolver` hydrates a `#[Dto]` parameter through it: from the parsed body when the
    request factory parsed one, otherwise from the raw body, decoded within the serializer's limits. PUT and
    PATCH bodies, which the request factory leaves unparsed, now hydrate DTOs too.
  - `ControllerResponseConverter` writes a returned `#[Dto]` as a `200` JSON response, the shape the OpenAPI
    document describes.
  - `ControllerDispatcher` takes the serializer by constructor and hands it to its default converter;
    `AbstractKernel`'s default wiring passes the registered serializer to the resolver and the dispatcher.
  Without a serializer, every path behaves as before.

### Changed
- `ControllerDispatcher` reads the route-params attribute through `Constant::ATTR_PARAMS` (from
  `waffle-commons/contracts` 0.1.0-beta7). The name is still `_params` (CARRY-06).

## [0.1.0-beta6] — 2026-09

**Theme: output escaping and route-parameter validation.**

### Fixed
- Bare `string` returns from a controller are escaped by default (`htmlspecialchars`), with an explicit `RawHtml` opt-out for trusted markup; the response CSP gained `form-action 'self'` and `base-uri 'self'` (Beta6 audit FIX-01).
- Route parameters are validated before casting: a non-numeric segment bound to an `int` parameter is rejected with the same 422 `ValidationException` the DTO path uses, instead of silently coercing to `0`.

### Documentation
- The README now links into the central Diátaxis documentation tree (DOC-02).

## [0.1.0-beta5] — 2026-07-08

**Theme: AOT fast-path, reactive flush & immutable kernel.**

### Added
- `Factory\CompiledContainerLoader` — AOT-01 kernel fast path. When `WAFFLE_AOT=1` and a compiled artifact (`var/cache/CompiledContainer.php`) exists and loads cleanly, `Abstract\AbstractKernel::boot()` swaps the locked runtime container for the reflection-free `Contracts\Container\CompiledContainerInterface` wrapper; on any miss (disabled, missing/corrupt artifact, wrong class, construction failure) it logs a PSR-3 `warning` and returns the runtime container **unchanged** (RFC-019 mandatory fallback). A successful load emits a prominent staleness warning since the artifact is not fingerprinted against current code (AOT-04).
- `Event\Listener\BroadcastFlushListener` — on `Event\TerminateEvent`, drains the request-scoped `Reactive\RequestBroadcastBuffer` and publishes each recorded mutation through a `Contracts\Reactive\BroadcastTransportInterface` after the response is emitted (REACTIVE-01 / AXE3).
- `Reactive\RequestBroadcastBuffer` — request-scoped, in-memory accumulator of `#[Broadcast]` write-hook mutations with no I/O on the hot path; implements `Contracts\Service\ResettableInterface` **directly** so the kernel empties it after every request.
- `Reactive\Sse\SseBroadcastTransport` — Server-Sent Events transport that serializes each `MutationRecord` into the SSE wire format and writes to an injected sink, sanitizing the channel against CR/LF/NUL SSE field-injection.
- `Event\Listener\DeferredTaskFlushListener` — on `Event\TerminateEvent`, drains the deferred-task queue via `Contracts\Async\TaskRunnerInterface` so short post-response work runs out of the user-perceived latency path; wraps the whole drain in a catch-all so a teardown failure can never break `terminate()` (ASYNC-01).

### Changed
- `Abstract\AbstractKernel` now requires every collaborator (config, container, security, middleware stack, logger) as a **mandatory constructor parameter**, so a half-built kernel is unrepresentable. The nullable fields, `set*()` setters, and `validateState()` temporal-coupling machinery are removed; only the lifecycle event dispatcher remains an optional boot-time `#[WorkerSafe]` setter (ARCH-03). `Kernel` mirrors the new constructor signature.
- `Handler\ControllerResponseConverter` opens a `waffle.response.convert` internal telemetry span (default `NullTracer`, no-op unless an OTel bridge is wired) and records the resolved `http.response.status_code` (OBS-01).
- `Abstract\AbstractKernel::logAndThrow()` is now typed `: never` — the always-throwing helper no longer claims a `void` return (MODERN-02).

## [0.1.0-beta4] — 2026-06-13

**Theme: kernel lifecycle extensibility & diagnostics.**

### Added
- Typed kernel lifecycle events dispatched by `Abstract\AbstractKernel` — `Event\RequestReceivedEvent`, `Event\ResponseGeneratedEvent`, `Event\TerminateEvent` (ARCH-04).
- `Event\Listener\OrphanedConnectionListener` — on `TerminateEvent`, emits a PSR-3 `warning` for a pooled PDO connection left open at request end (DIAG-03).

### Changed
- `Handler\ControllerDispatcher` resolves response factories via an explicit `instanceof ResponseFactoryAwareInterface` check rather than method-existence heuristics (ARCH-05).
- Worker-safety migration to igor-php 0.7 (`#[WorkerSafe]`).

## [0.1.0-beta3] — 2026-06-07

**Theme: identity federation & stateless persistence (ecosystem wave).**

### Changed
- `AbstractKernel` drains resettable loggers on kernel reset and implements the new `Contracts\Core\TerminableInterface` (post-response teardown hook for the FrankenPHP worker loop).
- Dependency-injection behaviour documented inline in `AbstractController` / `AbstractKernel` (no behavioural change).
- Lockstep version bump; `composer.lock` refreshed with the beta-3 dependency wave.

## [0.1.0-beta2.1] — 2026-05-30

### Changed
- Lockstep re-tag of `0.1.0-beta2` (umbrella housekeeping patch) — no source changes in this component.

## [0.1.0-beta2] — 2026-05-29

### Changed
- Lockstep version bump only. No behavioural changes since `0.1.0-beta1`.
- `composer.lock` refreshed to align with the ecosystem-wide dependency wave.

## [0.1.0-beta1]

See the umbrella [CHANGELOG](../CHANGELOG.md#010-beta1) for the full Beta-1 narrative — `AbstractKernel::handle()` resolves the terminal handler from the container under `RequestHandlerInterface` (decoupling); native DTO validation pipeline (`#[Dto]` + Property Hooks → `ValidationException` → RFC 7807 `422`).
