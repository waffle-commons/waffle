<?php

declare(strict_types=1);

namespace WaffleTests\Factory;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use Waffle\Factory\ContainerFactory;
use WaffleTests\AbstractTestCase as TestCase;
use WaffleTests\Helper\Controller\TempController;
use WaffleTests\Helper\MockContainer;
use WaffleTests\Helper\Service\TempService;

#[CoversClass(ContainerFactory::class)]
#[AllowMockObjectsWithoutExpectations]
final class ContainerFactoryTest extends TestCase
{
    private ?string $tempDir = null;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // Create a temporary directory for tests that need to write files
        $this->tempDir = sys_get_temp_dir() . '/waffle_test_factory_' . uniqid('', true);
        mkdir($this->tempDir, 0o777, true);
    }

    #[\Override]
    protected function tearDown(): void
    {
        // Clean up the temporary directory
        if ($this->tempDir && is_dir($this->tempDir)) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->tempDir, \RecursiveDirectoryIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );

            foreach ($files as $fileinfo) {
                $todo = $fileinfo->isDir() ? 'rmdir' : 'unlink';
                $todo($fileinfo->getRealPath());
            }

            rmdir($this->tempDir);
        }
        parent::tearDown();
    }

    public function testCreateRegistersServicesFromDirectory(): void
    {
        // On pointe directement sur le vrai répertoire des classes Helper de test.
        // L'autoloader de Composer se chargera de les trouver.
        $helperDir = __DIR__ . '/../Helper';

        // Action
        $container = $this->createRealContainer();
        $factory = new ContainerFactory();
        $factory->create(container: $container, directory: $helperDir);

        // Assertions
        // On vérifie que la factory a bien enregistré les services dans le conteneur.
        static::assertTrue($container->has(id: TempService::class));
        static::assertTrue($container->has(id: TempController::class));
    }

    public function testCreateRegistersServicesFromFile(): void
    {
        // On pointe directement sur le vrai répertoire des classes Helper de test.
        // L'autoloader de Composer se chargera de les trouver.
        $helperDir = __DIR__ . '/../Helper/TempService.php';

        // Action
        $container = $this->createRealContainer();
        $factory = new ContainerFactory();
        $factory->create(container: $container, directory: $helperDir);

        static::assertTrue($container->has(id: TempService::class));
    }

    public function testCreateRegistersOnlyClassesFromPhpFiles(): void
    {
        // M-kernel-22: a non-PHP file (a README, a .gitkeep, a backup) is skipped
        // instead of failing the boot, only a name ending in `.php` is parsed, and a
        // PHP file declaring no class registers nothing (never the empty id).
        file_put_contents($this->tempDir . '/invalid_file.txt', 'This is not a PHP class.');
        touch($this->tempDir . '/.gitkeep');
        file_put_contents($this->tempDir . '/Backup.php.bak', '<?php namespace Skipped; final class Backup {}');
        file_put_contents($this->tempDir . '/x.phpunit.xml', '<?php namespace Skipped; final class Xml {}');
        file_put_contents($this->tempDir . '/functions.php', '<?php function waffle_helper(): void {}');
        file_put_contents($this->tempDir . '/Kept.php', '<?php namespace Scanned; final class Kept {}');

        $container = new MockContainer();
        new ContainerFactory()->create(container: $container, directory: $this->tempDir);

        static::assertTrue($container->has('Scanned\\Kept'));
        static::assertFalse($container->has('Skipped\\Backup'));
        static::assertFalse($container->has('Skipped\\Xml'));
        static::assertFalse($container->has(''), 'a class-less file never registers the empty id');
    }
}
