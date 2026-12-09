<?php

declare(strict_types=1);

namespace WaffleTests\Abstract;

use IgorPhp\IgorBundle\Attribute\WorkerSafe;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use ReflectionProperty;
use Waffle\Abstract\AbstractController;
use Waffle\Exception\RenderingException;

#[AllowMockObjectsWithoutExpectations]
class AbstractControllerTest extends TestCase
{
    public function testJsonResponseCreatesValidResponse(): void
    {
        $controller = new class extends AbstractController {
            public function testJson(array $data)
            {
                return $this->jsonResponse($data);
            }
        };

        $factory = $this->createMock(ResponseFactoryInterface::class);
        $response = $this->createMock(ResponseInterface::class);
        $stream = $this->createMock(StreamInterface::class);

        $response->method('getBody')->willReturn($stream);
        $response
            ->expects($this->once())
            ->method('withHeader')
            ->with('Content-Type', 'application/json')
            ->willReturnSelf();

        $factory->expects($this->once())->method('createResponse')->with(200)->willReturn($response);

        $controller->setResponseFactory($factory);
        $controller->testJson(['key' => 'value']);
    }

    public function testJsonResponseWrapsJsonExceptionInRenderingException(): void
    {
        $controller = new class extends AbstractController {
            public function testJson(array $data)
            {
                return $this->jsonResponse($data);
            }
        };

        $factory = $this->createMock(ResponseFactoryInterface::class);
        $response = $this->createMock(ResponseInterface::class);
        $factory->method('createResponse')->willReturn($response);

        $controller->setResponseFactory($factory);

        // Invalid UTF-8 makes json_encode throw under JSON_THROW_ON_ERROR.
        $this->expectException(RenderingException::class);

        $controller->testJson(['bad' => "\xB1\x31"]);
    }

    public function testTheResponseFactoryIsWorkerSafeSoAContainerMayShareTheController(): void
    {
        // An application may register a controller as a shared container instance. A container
        // locks on every boot (D-076), and its dev-mode compliance scan (DIAG-02) reads #[WorkerSafe]
        // on a class or a property, never on a method: with the attribute on the setter alone, the
        // inherited property made such a controller fail to boot in development.
        $property = new ReflectionProperty(AbstractController::class, 'responseFactory');

        static::assertCount(1, $property->getAttributes(WorkerSafe::class));
    }
}
