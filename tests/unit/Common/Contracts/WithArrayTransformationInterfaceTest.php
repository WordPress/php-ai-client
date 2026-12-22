<?php

declare(strict_types=1);

namespace WordPress\AiClient\Tests\unit\Common\Contracts;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use WordPress\AiClient\Common\Contracts\WithArrayTransformationInterface;

/**
 * @coversNothing
 */
class WithArrayTransformationInterfaceTest extends TestCase
{
    /**
     * Tests that fromArray() has no native return type in the interface.
     */
    public function testInterfaceFromArrayHasNoNativeReturnType(): void
    {
        $this->assertNull(
            (new ReflectionMethod(WithArrayTransformationInterface::class, 'fromArray'))->getReturnType()
        );
    }
}
