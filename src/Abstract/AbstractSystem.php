<?php

declare(strict_types=1);

namespace Waffle\Abstract;

use Waffle\Commons\Contracts\Core\KernelInterface;
use Waffle\Commons\Contracts\Security\SecurityInterface;
use Waffle\Trait\SystemTrait;

/**
 * The kernel's system: it boots against the kernel and holds the security and configuration it wires. An
 * internal binding of waffle; contracts no longer carries a SystemInterface for it (D-156).
 */
abstract class AbstractSystem
{
    use SystemTrait;

    protected(set) SecurityInterface $security;

    protected(set) object $config;

    /** Boots the system against `$kernel` and returns it. */
    abstract public function boot(KernelInterface $kernel): static;
}
