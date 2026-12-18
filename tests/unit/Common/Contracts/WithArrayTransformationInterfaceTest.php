<?php

declare(strict_types=1);

namespace WordPress\AiClient\Tests\unit\Common\Contracts;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use WordPress\AiClient\Common\Contracts\WithArrayTransformationInterface;

/**
 * @covers \WordPress\AiClient\Common\Contracts\WithArrayTransformationInterface
 */
class WithArrayTransformationInterfaceTest extends TestCase
{
    /**
     * Tests that fromArray() has no native return type in the interface or any implementation.
     *
     * PHP 7.4.0 to 7.4.11 can fatal when an implementation narrows the return type (PHP bug #80126).
     */
    public function testFromArrayHasNoNativeReturnType(): void
    {
        $this->assertNull(
            (new ReflectionMethod(WithArrayTransformationInterface::class, 'fromArray'))->getReturnType()
        );

        $srcDir = dirname(__DIR__, 4) . DIRECTORY_SEPARATOR . 'src';
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcDir));
        $implementations = [];

        foreach ($files as $file) {
            if ($file->getExtension() !== 'php' || !ctype_upper($file->getFilename()[0])) {
                continue;
            }

            $relativePath = substr($file->getPathname(), strlen($srcDir) + 1, -4);
            $className = 'WordPress\\AiClient\\' . str_replace(DIRECTORY_SEPARATOR, '\\', $relativePath);

            if (!class_exists($className)) {
                continue;
            }

            $reflection = new ReflectionClass($className);
            if (!$reflection->implementsInterface(WithArrayTransformationInterface::class)) {
                continue;
            }

            $method = $reflection->getMethod('fromArray');
            if ($method->getDeclaringClass()->getName() !== $className) {
                continue;
            }

            $implementations[] = $className;
            $this->assertNull(
                $method->getReturnType(),
                $className . '::fromArray() must not declare a native return type.'
            );
        }

        $this->assertNotEmpty($implementations);
    }
}
