<?php

declare(strict_types=1);

namespace WordPress\AiClient\Tests\unit\Providers\ApiBasedImplementation;

use PHPUnit\Framework\TestCase;
use WordPress\AiClient\Providers\DTO\ProviderMetadata;
use WordPress\AiClient\Providers\Models\DTO\ModelConfig;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Tools\DTO\FunctionDeclaration;

/**
 * @covers \WordPress\AiClient\Providers\ApiBasedImplementation\AbstractApiBasedModel
 */
class AbstractApiBasedModelTest extends TestCase
{
    /**
     * @var ModelMetadata
     */
    private $modelMetadata;

    /**
     * @var ProviderMetadata
     */
    private $providerMetadata;

    protected function setUp(): void
    {
        parent::setUp();

        $this->modelMetadata = $this->createStub(ModelMetadata::class);
        $this->providerMetadata = $this->createStub(ProviderMetadata::class);
    }

    /**
     * Tests that the default hook returns the original parameters.
     *
     * @return void
     */
    public function testPrepareFunctionParametersDefaultsToOriginal(): void
    {
        $model = new class ($this->modelMetadata, $this->providerMetadata) extends MockApiBasedModel {
            /**
             * {@inheritDoc}
             */
            public function prepareFunctionParametersForRequest(
                FunctionDeclaration $functionDeclaration
            ): ?array {
                return parent::prepareFunctionParametersForRequest($functionDeclaration);
            }
        };
        foreach ([null, [], ['type' => 'object']] as $parameters) {
            $declaration = new FunctionDeclaration(
                'lookup',
                'Looks up an item.',
                $parameters,
                ['readOnlyHint' => true]
            );

            $this->assertSame($parameters, $model->prepareFunctionParametersForRequest($declaration));
        }
    }

    /**
     * Tests that the default hook converts empty object maps in the parameters to objects.
     *
     * @return void
     */
    public function testPrepareFunctionParametersConvertsEmptySchemaObjectMaps(): void
    {
        $model = new class ($this->modelMetadata, $this->providerMetadata) extends MockApiBasedModel {
            /**
             * {@inheritDoc}
             */
            public function prepareFunctionParametersForRequest(
                FunctionDeclaration $functionDeclaration
            ): ?array {
                return parent::prepareFunctionParametersForRequest($functionDeclaration);
            }
        };
        $declaration = new FunctionDeclaration(
            'lookup',
            'Looks up an item.',
            ['type' => 'object', 'properties' => []]
        );

        $this->assertSame(
            '{"type":"object","properties":{}}',
            json_encode($model->prepareFunctionParametersForRequest($declaration), JSON_THROW_ON_ERROR)
        );
    }

    /**
     * Tests the constructor and initial state.
     *
     * @return void
     */
    public function testConstructorAndInitialState(): void
    {
        $model = new MockApiBasedModel($this->modelMetadata, $this->providerMetadata);

        $this->assertSame($this->modelMetadata, $model->metadata());
        $this->assertSame($this->providerMetadata, $model->providerMetadata());
        $this->assertInstanceOf(ModelConfig::class, $model->getConfig());
        $this->assertEquals([], $model->getConfig()->toArray());
    }

    /**
     * Tests the metadata() method.
     *
     * @return void
     */
    public function testMetadata(): void
    {
        $model = new MockApiBasedModel($this->modelMetadata, $this->providerMetadata);
        $this->assertSame($this->modelMetadata, $model->metadata());
    }

    /**
     * Tests the providerMetadata() method.
     *
     * @return void
     */
    public function testProviderMetadata(): void
    {
        $model = new MockApiBasedModel($this->modelMetadata, $this->providerMetadata);
        $this->assertSame($this->providerMetadata, $model->providerMetadata());
    }

    /**
     * Tests the setConfig() and getConfig() methods.
     *
     * @return void
     */
    public function testSetConfigAndGetConfig(): void
    {
        $model = new MockApiBasedModel($this->modelMetadata, $this->providerMetadata);
        $initialConfig = $model->getConfig();

        $newConfig = ModelConfig::fromArray(['temperature' => 0.7]);
        $model->setConfig($newConfig);

        $this->assertSame($newConfig, $model->getConfig());
        $this->assertNotSame($initialConfig, $model->getConfig());
        $this->assertEquals(['temperature' => 0.7], $model->getConfig()->toArray());
    }
}
