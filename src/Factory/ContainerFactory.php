<?php

declare(strict_types=1);

namespace Waffle\Factory;

use Waffle\Commons\Contracts\Constant\Constant;
use Waffle\Commons\Contracts\Container\ContainerInterface;
use Waffle\Commons\Utils\Service\ClassParser;

/**
 * Registers every class declared under a services or controllers directory (or in
 * one file) in the container, at boot. Only a file whose name ends in `.php` is
 * parsed; any other file (a README, a `.gitkeep`, a backup) and a PHP file that
 * declares no class are skipped. An id the container already serves is left as is.
 */
final class ContainerFactory
{
    public function __construct(
        private readonly ClassParser $parser = new ClassParser(),
    ) {}

    public function create(ContainerInterface $container, ?string $directory = null): void
    {
        if ($directory === null || !is_dir($directory)) {
            return;
        }

        foreach ($this->scanDirectory($directory) as $class) {
            if ($container->has(id: $class)) {
                continue;
            }

            $container->set(id: $class, concrete: $class);
        }
    }

    /**
     * @return list<string>
     */
    private function scanDirectory(string $directory): array
    {
        $classes = [];
        $paths = scandir($directory);

        if ($paths === false) {
            return $classes;
        }

        foreach ($paths as $path) {
            if ($path === Constant::CURRENT_DIR || $path === Constant::PREVIOUS_DIR) {
                continue;
            }

            $file = $directory . DIRECTORY_SEPARATOR . $path;

            if (is_dir($file)) {
                array_push($classes, ...$this->scanDirectory($file));
                continue;
            }

            if (!str_ends_with($path, Constant::PHPEXT)) {
                continue;
            }

            $className = $this->parser->className($file);
            if ($className !== '') {
                $classes[] = $className;
            }
        }

        return $classes;
    }
}
