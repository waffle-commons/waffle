<?php

declare(strict_types=1);

namespace WaffleTests\Helper;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface as PsrContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Waffle\Commons\Contracts\Container\LockableContainerInterface;

class MockContainer implements LockableContainerInterface, PsrContainerInterface
{
    private array $services = [];
    private array $building = [];

    #[\Override]
    public function get(string $id): object
    {
        // An id it does not hold still resolves when it names a class (autowiring).
        if (!$this->has($id) && !class_exists($id)) {
            throw new class("Service or class \"{$id}\" not found.") extends \Exception implements
                NotFoundExceptionInterface {};
        }

        $instance = $this->resolve($id);
        if (!is_object($instance)) {
            throw new class("Entry \"{$id}\" is not an object.") extends \Exception implements
                ContainerExceptionInterface {};
        }

        return $instance;
    }

    /** The kernel locks its container once configured; the double stays open so tests can rewire it. */
    #[\Override]
    public function lock(): void {}

    private function resolve(string $id)
    {
        // Check for circular dependency
        if (array_key_exists($id, $this->building)) {
            throw new class('Circular dependency detected') extends \Exception implements
                ContainerExceptionInterface {};
        }

        /** @var mixed $entry */
        $entry = $this->services[$id] ?? $id;

        // If it's already an instance (and not a closure), return it
        if (is_object($entry) && !$entry instanceof \Closure) {
            return $entry;
        }

        $this->building[$id] = true;

        try {
            /** @var mixed $instance */
            $instance = match (true) {
                $entry instanceof \Closure => $entry($this),
                is_string($entry) && class_exists($entry) => $this->instantiate($entry),
                default => $entry,
            };

            // Cache the instance for singleton behavior
            $this->services[$id] = $instance;
        } finally {
            unset($this->building[$id]);
        }

        return $instance;
    }

    private function instantiate(string $class): object
    {
        if (!class_exists($class) && !interface_exists($class)) {
            throw new \InvalidArgumentException("Class or interface \"{$class}\" does not exist.");
        }
        $reflector = new \ReflectionClass($class);

        if (!$reflector->isInstantiable()) {
            throw new class("Class {$class} is not instantiable") extends \Exception implements
                ContainerExceptionInterface {};
        }

        $constructor = $reflector->getConstructor();

        if ($constructor === null) {
            return $reflector->newInstance();
        }

        $dependencies = [];
        foreach ($constructor->getParameters() as $param) {
            $type = $param->getType();

            if ($type instanceof \ReflectionNamedType && !$type->isBuiltin()) {
                $dependencies[] = $this->get($type->getName());
                continue;
            }

            if ($param->isDefaultValueAvailable()) {
                $dependencies[] = $param->getDefaultValue();
                continue;
            }

            if ($type && $type->allowsNull()) {
                $dependencies[] = null;
                continue;
            }

            throw new class("Cannot resolve primitive parameter \"{$param->getName()}\".") extends \Exception implements
                ContainerExceptionInterface {};
        }

        return (object) $reflector->newInstanceArgs($dependencies);
    }

    #[\Override]
    public function has(string $id): bool
    {
        return array_key_exists($id, $this->services) || class_exists($id);
    }

    #[\Override]
    public function set(string $id, mixed $concrete): void
    {
        $this->services[$id] = $concrete;
    }

    #[\Override]
    public function reset(): void
    {
        $this->services = [];
    }
}
