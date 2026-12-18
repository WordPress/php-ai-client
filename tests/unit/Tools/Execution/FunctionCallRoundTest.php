<?php

declare(strict_types=1);

namespace WordPress\AiClient\Tests\unit\Tools\Execution;

use PHPUnit\Framework\TestCase;
use WordPress\AiClient\Builders\PromptBuilder;
use WordPress\AiClient\Common\Exception\InvalidArgumentException;
use WordPress\AiClient\Events\BeforeGenerateResultEvent;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\DTO\ModelMessage;
use WordPress\AiClient\Messages\DTO\UserMessage;
use WordPress\AiClient\Results\Enums\FinishReasonEnum;
use WordPress\AiClient\Tests\mocks\MockEventDispatcher;
use WordPress\AiClient\Tests\mocks\MockFunctionCallResolver;
use WordPress\AiClient\Tests\traits\MockModelCreationTrait;
use WordPress\AiClient\Tools\DTO\FunctionCall;
use WordPress\AiClient\Tools\DTO\FunctionResponse;
use WordPress\AiClient\Tools\Execution\FunctionCallRound;

/**
 * @covers \WordPress\AiClient\Tools\Execution\FunctionCallRound
 */
class FunctionCallRoundTest extends TestCase
{
    use MockModelCreationTrait;

    /**
     * Creates a model message with the given parts.
     *
     * @param string|FunctionCall ...$parts The text and function call parts.
     * @return ModelMessage The model message.
     */
    private function createModelMessage(...$parts): ModelMessage
    {
        return new ModelMessage(array_map(static fn($part): MessagePart => new MessagePart($part), $parts));
    }

    /**
     * Tests that the round lists the calls of all model messages in order.
     *
     * @return void
     */
    public function testGetFunctionCallsReturnsCallsOfAllMessagesInOrder(): void
    {
        $first = new FunctionCall('call-1', 'get_weather');
        $second = new FunctionCall('call-2', 'get_time');
        $third = new FunctionCall('call-3', 'get_news');
        $messages = [
            $this->createModelMessage('Let me check.', $first, $second),
            $this->createModelMessage($third),
        ];

        $round = new FunctionCallRound(...$messages);

        $this->assertSame($messages, $round->getModelMessages());
        $this->assertSame([$first, $second, $third], $round->getFunctionCalls());
        $this->assertTrue($round->hasFunctionCalls());
    }

    /**
     * Tests that a turn without calls has nothing to resolve.
     *
     * @return void
     */
    public function testTurnWithoutCallsHasNothingToResolve(): void
    {
        $round = new FunctionCallRound($this->createModelMessage('Done.'));
        $resolver = new MockFunctionCallResolver();

        $this->assertFalse($round->hasFunctionCalls());
        $this->assertSame([], $round->getUnresolvableCalls($resolver));
        $this->assertSame([], $round->resolve($resolver));
        $this->assertSame([], $resolver->checkedCalls);
    }

    /**
     * Tests that the round only accepts model messages.
     *
     * @return void
     */
    public function testRejectsMessagesWithoutModelRole(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A function call round only accepts model messages.');

        new FunctionCallRound(new UserMessage([new MessagePart('Hello')]));
    }

    /**
     * Tests that unsupported calls and calls without a name are reported without running anything.
     *
     * @return void
     */
    public function testGetUnresolvableCallsReportsUnsupportedAndUnnamedCalls(): void
    {
        $supported = new FunctionCall('call-1', 'get_weather');
        $unsupported = new FunctionCall('call-2', 'custom_tool');
        $unnamed = new FunctionCall('call-3');
        $round = new FunctionCallRound($this->createModelMessage($supported, $unsupported, $unnamed));
        $resolver = new MockFunctionCallResolver(
            static fn(FunctionCall $call): bool => $call->getName() !== 'custom_tool'
        );

        $this->assertSame([$unsupported, $unnamed], $round->getUnresolvableCalls($resolver));
        $this->assertSame([], $resolver->resolvedCalls);
    }

    /**
     * Tests that each model message with calls gets its own response message.
     *
     * @return void
     */
    public function testResolveReturnsOneResponseMessagePerModelMessageWithCalls(): void
    {
        $round = new FunctionCallRound(
            $this->createModelMessage(
                new FunctionCall('call-1', 'get_weather'),
                new FunctionCall('call-2', 'get_time')
            ),
            $this->createModelMessage('No calls here.'),
            $this->createModelMessage(new FunctionCall('call-3', 'get_news'))
        );
        $resolver = new MockFunctionCallResolver();

        $responseMessages = $round->resolve($resolver);

        $this->assertCount(2, $responseMessages);
        $responseIds = array_map(
            static function ($message): array {
                return array_map(
                    static function (MessagePart $part): ?string {
                        $response = $part->getFunctionResponse();
                        return $response !== null ? $response->getId() : null;
                    },
                    $message->getParts()
                );
            },
            $responseMessages
        );
        $this->assertSame([['call-1', 'call-2'], ['call-3']], $responseIds);
        $this->assertTrue($responseMessages[0]->getRole()->isUser());
        $this->assertTrue($responseMessages[1]->getRole()->isUser());
        $this->assertCount(3, $resolver->resolvedCalls);
    }

    /**
     * Tests that no call runs when any call of the turn cannot be resolved.
     *
     * @return void
     */
    public function testResolveChecksAllCallsBeforeExecutingAny(): void
    {
        $round = new FunctionCallRound(
            $this->createModelMessage(new FunctionCall('call-1', 'get_weather')),
            $this->createModelMessage(new FunctionCall('call-2', 'custom_tool'))
        );
        $resolver = new MockFunctionCallResolver(
            static fn(FunctionCall $call): bool => $call->getName() !== 'custom_tool'
        );

        try {
            $round->resolve($resolver);
            $this->fail('Expected an exception for the unsupported call.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('getUnresolvableCalls()', $e->getMessage());
        }

        $this->assertSame([], $resolver->resolvedCalls);
    }

    /**
     * Tests that a response must keep the ID of the call it answers.
     *
     * @return void
     */
    public function testResolveRejectsResponseWithDifferentId(): void
    {
        $round = new FunctionCallRound($this->createModelMessage(new FunctionCall('call-1', 'get_weather')));
        $resolver = new MockFunctionCallResolver(
            null,
            static fn(FunctionCall $call): FunctionResponse => new FunctionResponse('other', 'get_weather', [])
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The function response does not match the requested call.');

        $round->resolve($resolver);
    }

    /**
     * Tests that a response to a call without an ID must keep the call name.
     *
     * @return void
     */
    public function testResolveRejectsResponseWithDifferentNameForCallWithoutId(): void
    {
        $round = new FunctionCallRound($this->createModelMessage(new FunctionCall(null, 'get_weather')));
        $resolver = new MockFunctionCallResolver(
            null,
            static fn(FunctionCall $call): FunctionResponse => new FunctionResponse(null, 'get_time', [])
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The function response does not match the requested call.');

        $round->resolve($resolver);
    }

    /**
     * Tests the intended use: the caller continues the conversation on the same builder.
     *
     * @return void
     */
    public function testContinuesConversationWithPromptBuilder(): void
    {
        $model = $this->createScriptedTextGenerationModel([
            $this->createTestResultWithMessage(
                $this->createModelMessage(new FunctionCall('call-1', 'get_weather', ['city' => 'Berlin'])),
                null,
                FinishReasonEnum::toolCalls()
            ),
            $this->createTestResult('Sunny in Berlin.'),
        ]);
        $dispatcher = new MockEventDispatcher();
        $resolver = new MockFunctionCallResolver();
        $builder = (new PromptBuilder($this->createRegistryWithMockProvider(), 'Weather in Berlin?', $dispatcher))
            ->usingModel($model);

        $result = $builder->generateTextResult();
        $round = new FunctionCallRound($result->toMessage());
        $this->assertSame([], $round->getUnresolvableCalls($resolver));
        $builder->withMessages(...$round->getModelMessages(), ...$round->resolve($resolver));
        $result = $builder->generateTextResult();

        $this->assertSame('Sunny in Berlin.', $result->toText());

        $beforeEvents = $dispatcher->getDispatchedEventsOfType(BeforeGenerateResultEvent::class);
        $this->assertCount(2, $beforeEvents);
        $followUpMessages = $beforeEvents[1]->getMessages();
        $this->assertCount(3, $followUpMessages);
        $this->assertTrue($followUpMessages[0]->getRole()->isUser());
        $this->assertTrue($followUpMessages[1]->getRole()->isModel());
        $this->assertTrue($followUpMessages[2]->getRole()->isUser());
        $functionResponse = $followUpMessages[2]->getParts()[0]->getFunctionResponse();
        $this->assertNotNull($functionResponse);
        $this->assertSame('call-1', $functionResponse->getId());
    }
}
