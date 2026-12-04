<?php

declare(strict_types=1);

namespace WaffleTests\Standards;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionType;
use SplFileInfo;
use Waffle\Handler\ControllerResponseConverter;

/**
 * M-kernel-03: no internal signature in the source declares the catch-all type, natively or in a `@param`,
 * `@return` or `@var` tag, and no `@var` annotation names it. An internal signature is a private method, or any
 * method of an `@internal` class. What is left of that type in src is public and comes from a contract
 * (`ResponseConverterInterface::convert()`, `ArgumentResolverInterface::resolve()`,
 * `ReflectionServiceInterface::newInstance()`), which an implementation cannot narrow.
 */
#[CoversNothing]
final class NoMixedInternalSignatureTest extends TestCase
{
    private const string MIXED_TAG = '/@(?:param|return|var)\b[^\n]*\bmixed\b/';

    private const string MIXED_VAR = '/@var\s[^\n]*\bmixed\b/';

    public function testNoInternalSignatureDeclaresMixed(): void
    {
        $scanned = [];
        $offenders = [];
        foreach (self::sourceFiles() as $path) {
            $class = self::classOf($path);
            if (!class_exists($class) && !trait_exists($class)) {
                continue;
            }

            $reflection = new ReflectionClass($class);
            $scanned[] = $reflection->getName();
            $internal = self::isInternal($reflection);
            foreach ($reflection->getMethods() as $method) {
                if ($method->getDeclaringClass()->getName() !== $reflection->getName()) {
                    continue;
                }

                if (($internal || $method->isPrivate()) && self::declaresMixed($method)) {
                    $offenders[] = $reflection->getName() . '::' . $method->getName() . '()';
                }
            }
        }

        static::assertContains(ControllerResponseConverter::class, $scanned, 'The scan must reach the handlers.');
        static::assertSame([], $offenders);
    }

    public function testNoVarAnnotationSpellsMixed(): void
    {
        $annotations = 0;
        $offenders = [];
        foreach (self::sourceFiles() as $path) {
            $source = file_get_contents($path);
            static::assertIsString($source);
            foreach (token_get_all($source) as $token) {
                if (!is_array($token) || $token[0] !== T_DOC_COMMENT || !str_contains($token[1], '@var')) {
                    continue;
                }

                ++$annotations;
                if (preg_match(self::MIXED_VAR, $token[1]) === 1) {
                    $offenders[] = basename($path) . ' (line ' . $token[2] . ')';
                }
            }
        }

        static::assertGreaterThan(0, $annotations, 'The scan must reach the @var annotations.');
        static::assertSame([], $offenders);
    }

    /**
     * @return list<string>
     */
    private static function sourceFiles(): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(self::sourceRoot(), FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }

            $files[] = $file->getPathname();
        }

        sort($files);

        return $files;
    }

    private static function sourceRoot(): string
    {
        return dirname(__DIR__, 3) . '/src';
    }

    /**
     * The PSR-4 class name of a source file: `Waffle\` plus its path under src, without `.php`.
     */
    private static function classOf(string $path): string
    {
        $relative = substr($path, strlen(self::sourceRoot()) + 1, -4);

        return 'Waffle\\' . str_replace('/', '\\', $relative);
    }

    /**
     * @param ReflectionClass<object> $class
     */
    private static function isInternal(ReflectionClass $class): bool
    {
        $doc = $class->getDocComment();

        return $doc !== false && str_contains($doc, '@internal');
    }

    private static function declaresMixed(ReflectionMethod $method): bool
    {
        if (self::isMixed($method->getReturnType())) {
            return true;
        }

        foreach ($method->getParameters() as $parameter) {
            if (self::isMixed($parameter->getType())) {
                return true;
            }
        }

        $doc = $method->getDocComment();

        return $doc !== false && preg_match(self::MIXED_TAG, $doc) === 1;
    }

    /**
     * The catch-all type always stands alone: it joins no union and takes no `?`.
     */
    private static function isMixed(?ReflectionType $type): bool
    {
        return $type instanceof ReflectionNamedType && $type->getName() === 'mixed';
    }
}
