<?php

declare(strict_types=1);

namespace WaffleTests\Exception;

use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use Waffle\Commons\Contracts\Exception\WaffleExceptionInterface;
use Waffle\Exception\WaffleException;
use WaffleTests\AbstractTestCase as TestCase;

final class WaffleExceptionTest extends TestCase
{
    public function testIsAFrameworkExceptionUnderTheContractsRoot(): void
    {
        // D-102: waffle's base exception, and every exception extending it, is a WaffleExceptionInterface.
        static::assertInstanceOf(WaffleExceptionInterface::class, new WaffleException('Boom'));
    }

    /** @deprecated since 0.1.0-beta8: tests the deprecated serialize() (B15); removed with it in 1.0.0-RC1 */
    #[IgnoreDeprecations]
    public function testSerializeReturnsCorrectStructureAndData(): void
    {
        $this->expectUserDeprecationMessageMatches(
            '/WaffleException::serialize\(\) is deprecated since 0\.1\.0-beta8/',
        );

        // --- Test Condition ---
        // We create a previous exception to simulate a chained exception scenario.
        $previousException = new \Exception('Root cause');
        // We instantiate our custom exception with a message, code, and the previous exception.
        $waffleException = new WaffleException(
            message: 'A waffle error occurred',
            code: 500,
            previous: $previousException,
        );

        // --- Execution ---
        // We call the serialize method that we want to test.
        $serializedData = $waffleException->serialize();

        // --- Assertions ---
        // We assert that the returned array has the expected structure.

        static::assertArrayHasKey('message', $serializedData);
        static::assertArrayHasKey('code', $serializedData);
        static::assertArrayHasKey('previous', $serializedData);

        // We assert that the data within the array is correct.
        static::assertSame('A waffle error occurred', $serializedData['message']);
        static::assertSame(500, $serializedData['code']);
        static::assertSame($previousException, $serializedData['previous']);
    }

    /** @deprecated since 0.1.0-beta8: tests the deprecated serialize() (B15); removed with it in 1.0.0-RC1 */
    #[IgnoreDeprecations]
    public function testSerializeHandlesNullPreviousException(): void
    {
        $this->expectUserDeprecationMessageMatches(
            '/WaffleException::serialize\(\) is deprecated since 0\.1\.0-beta8/',
        );

        // --- Test Condition ---
        // We instantiate the exception without a previous one.
        $waffleException = new WaffleException('Simple error', 404);

        // --- Execution ---
        $serializedData = $waffleException->serialize();

        // --- Assertions ---
        // We assert that the 'previous' key is null, as expected.
        static::assertNull($serializedData['previous']);
        static::assertSame('Simple error', $serializedData['message']);
        static::assertSame(404, $serializedData['code']);
    }
}
