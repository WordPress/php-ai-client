<?php

declare(strict_types=1);

namespace WordPress\AiClient\Builders;

use Psr\EventDispatcher\EventDispatcherInterface;
use WordPress\AiClient\Builders\Traits\ModelResolutionTrait;
use WordPress\AiClient\Common\Exception\InvalidArgumentException;
use WordPress\AiClient\Common\Exception\RuntimeException;
use WordPress\AiClient\Events\AfterGenerateResultEvent;
use WordPress\AiClient\Events\BeforeGenerateResultEvent;
use WordPress\AiClient\Files\DTO\File;
use WordPress\AiClient\Files\Enums\FileTypeEnum;
use WordPress\AiClient\Files\Enums\MediaOrientationEnum;
use WordPress\AiClient\Files\Util\FileInputUtil;
use WordPress\AiClient\Messages\DTO\Message;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\DTO\UserMessage;
use WordPress\AiClient\Messages\Enums\MessageRoleEnum;
use WordPress\AiClient\Messages\Enums\ModalityEnum;
use WordPress\AiClient\Providers\ModelResolver;
use WordPress\AiClient\Providers\Models\Contracts\ModelInterface;
use WordPress\AiClient\Providers\Models\DTO\ModelConfig;
use WordPress\AiClient\Providers\Models\DTO\ModelRequirements;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
use WordPress\AiClient\Providers\Models\ImageGeneration\Contracts\ImageGenerationModelInterface;
use WordPress\AiClient\Providers\Models\SpeechGeneration\Contracts\SpeechGenerationModelInterface;
use WordPress\AiClient\Providers\Models\TextGeneration\Contracts\TextGenerationModelInterface;
use WordPress\AiClient\Providers\Models\TextToSpeechConversion\Contracts\TextToSpeechConversionModelInterface;
use WordPress\AiClient\Providers\Models\VideoGeneration\Contracts\VideoGenerationModelInterface;
use WordPress\AiClient\Providers\ProviderRegistry;
use WordPress\AiClient\Results\DTO\GenerativeAiResult;
use WordPress\AiClient\Results\DTO\TokenUsage;
use WordPress\AiClient\Tools\Contracts\FunctionCallResolverInterface;
use WordPress\AiClient\Tools\DTO\FunctionCall;
use WordPress\AiClient\Tools\DTO\FunctionDeclaration;
use WordPress\AiClient\Tools\DTO\FunctionResponse;
use WordPress\AiClient\Tools\DTO\WebSearch;

/**
 * Fluent builder for constructing AI prompts.
 *
 * This class provides a fluent interface for building prompts with various
 * content types and model configurations. It automatically infers model
 * requirements based on the features used in the prompt.
 *
 * @since 0.1.0
 *
 * @phpstan-import-type MessageArrayShape from Message
 * @phpstan-import-type MessagePartArrayShape from MessagePart
 *
 * @phpstan-type Prompt string|MessagePart|Message|MessageArrayShape|list<string|MessagePart|MessagePartArrayShape>|list<Message>|null
 */
class PromptBuilder
{
    use ModelResolutionTrait;

    /**
     * Key in the result's additional data under which function call
     * resolution details are exposed.
     *
     * @since n.e.x.t
     */
    public const KEY_FUNCTION_CALL_RESOLUTION = 'functionCallResolution';

    /**
     * Default maximum number of function call resolution rounds.
     *
     * @since n.e.x.t
     */
    public const DEFAULT_MAX_FUNCTION_CALL_ITERATIONS = 5;

    /**
     * Stop reason: the model produced a response without function calls.
     *
     * @since n.e.x.t
     */
    public const STOP_REASON_COMPLETED = 'completed';

    /**
     * Stop reason: the model requested a function call the resolver cannot resolve.
     *
     * @since n.e.x.t
     */
    public const STOP_REASON_UNRESOLVED_FUNCTION_CALLS = 'unresolvedFunctionCalls';

    /**
     * Stop reason: the model produced one or more incomplete function calls.
     *
     * @since n.e.x.t
     */
    public const STOP_REASON_INCOMPLETE_FUNCTION_CALLS = 'incompleteFunctionCalls';

    /**
     * Stop reason: the maximum number of resolution rounds was reached.
     *
     * @since n.e.x.t
     */
    public const STOP_REASON_MAX_ITERATIONS = 'maxIterations';

    /**
     * @var list<Message> The messages in the conversation.
     */
    protected array $messages = [];

    /**
     * @var FunctionCallResolverInterface|null The resolver for automatic function call resolution, if enabled.
     */
    private ?FunctionCallResolverInterface $functionCallResolver = null;

    /**
     * @var int The maximum number of function call resolution rounds.
     */
    private int $maxFunctionCallIterations = self::DEFAULT_MAX_FUNCTION_CALL_ITERATIONS;

    /**
     * @var EventDispatcherInterface|null The event dispatcher for prompt lifecycle events.
     */
    private ?EventDispatcherInterface $eventDispatcher = null;

    // phpcs:disable Generic.Files.LineLength.TooLong
    /**
     * Constructor.
     *
     * @since 0.1.0
     *
     * @param ProviderRegistry $registry The provider registry for finding suitable models.
     * @param Prompt $prompt Optional initial prompt content.
     * @param EventDispatcherInterface|null $eventDispatcher Optional event dispatcher for lifecycle events.
     */
    // phpcs:enable Generic.Files.LineLength.TooLong
    public function __construct(
        ProviderRegistry $registry,
        $prompt = null,
        ?EventDispatcherInterface $eventDispatcher = null
    ) {
        $this->modelConfig = new ModelConfig();
        $this->modelResolver = new ModelResolver($registry);
        $this->eventDispatcher = $eventDispatcher;

        if ($prompt === null) {
            return;
        }

        // Check if it's a list of Messages - set as messages
        if ($this->isMessagesList($prompt)) {
            $this->messages = $prompt;
            return;
        }

        // Parse it as a user message
        $userMessage = $this->parseMessage($prompt, MessageRoleEnum::user());
        $this->messages[] = $userMessage;
    }

    /**
     * Creates a deep clone of this builder.
     *
     * Clones all mutable state including messages, model configuration, and request options.
     * Service objects (registry, model, event dispatcher) are intentionally NOT cloned
     * as they are shared dependencies.
     *
     * @since 0.4.2
     */
    public function __clone()
    {
        // Deep clone messages array (Message has __clone)
        $clonedMessages = [];
        foreach ($this->messages as $message) {
            $clonedMessages[] = clone $message;
        }
        $this->messages = $clonedMessages;

        // Clone model config (ModelConfig has __clone)
        $this->modelConfig = clone $this->modelConfig;

        // Clone model resolver (ModelResolver has __clone; clones request options)
        $this->modelResolver = clone $this->modelResolver;

        // Note: $eventDispatcher is a service object and is intentionally NOT
        // cloned - it should be a shared reference.
    }

    /**
     * Adds text to the current message.
     *
     * @since 0.1.0
     *
     * @param string $text The text to add.
     * @return self
     */
    public function withText(string $text): self
    {
        $part = new MessagePart($text);
        $this->appendPartToMessages($part);
        return $this;
    }

    /**
     * Adds a file to the current message.
     *
     * Accepts:
     * - File object
     * - URL string (remote file)
     * - Base64-encoded data string
     * - Data URI string (data:mime/type;base64,data)
     * - Local file path string
     *
     * Resolving a local file path reads from the filesystem. Only pass strings you control; for untrusted
     * input, construct a File via File::fromUrl(), File::fromDataUri() or File::fromBase64() instead.
     *
     * @since 0.1.0
     *
     * @param string|File $file The file (File object or string representation).
     * @param string|null $mimeType The MIME type (optional, ignored if File object provided).
     * @return self
     * @throws InvalidArgumentException If the file is invalid or MIME type cannot be determined.
     */
    public function withFile($file, ?string $mimeType = null): self
    {
        $file = $file instanceof File ? $file : FileInputUtil::fromString($file, $mimeType);
        $part = new MessagePart($file);
        $this->appendPartToMessages($part);
        return $this;
    }


    /**
     * Adds a function response to the current message.
     *
     * @since 0.1.0
     *
     * @param FunctionResponse $functionResponse The function response.
     * @return self
     */
    public function withFunctionResponse(FunctionResponse $functionResponse): self
    {
        $part = new MessagePart($functionResponse);
        $this->appendPartToMessages($part);
        return $this;
    }

    /**
     * Adds message parts to the current message.
     *
     * @since 0.1.0
     *
     * @param MessagePart ...$parts The message parts to add.
     * @return self
     */
    public function withMessageParts(MessagePart ...$parts): self
    {
        foreach ($parts as $part) {
            $this->appendPartToMessages($part);
        }
        return $this;
    }

    /**
     * Adds conversation history messages.
     *
     * Historical messages are prepended to the beginning of the message list,
     * before the current message being built.
     *
     * @since 0.1.0
     *
     * @param Message ...$messages The messages to add to history.
     * @return self
     */
    public function withHistory(Message ...$messages): self
    {
        // Prepend the history messages to the beginning of the messages array
        $this->messages = array_merge($messages, $this->messages);

        return $this;
    }

    /**
     * Appends complete messages to the end of the conversation.
     *
     * Unlike {@see self::withHistory()}, the messages are added after all
     * existing messages. This allows continuing a conversation, for example
     * by sending a model response with function calls back together with
     * the function responses.
     *
     * The last message must be a user message before generating, so a model
     * message should always be followed by a user message. The last appended
     * user message becomes the current message. Any parts added afterwards,
     * for example with {@see self::withText()}, are added to that message.
     *
     * @since n.e.x.t
     *
     * @param Message ...$messages The messages to append.
     * @return self
     */
    public function withMessages(Message ...$messages): self
    {
        $this->messages = array_merge($this->messages, $messages);

        return $this;
    }

    /**
     * Sets the system instruction.
     *
     * System instructions are stored in the model configuration and guide
     * the AI model's behavior throughout the conversation.
     *
     * @since 0.1.0
     *
     * @param string $systemInstruction The system instruction text.
     * @return self
     */
    public function usingSystemInstruction(string $systemInstruction): self
    {
        $this->modelConfig->setSystemInstruction($systemInstruction);
        return $this;
    }

    /**
     * Sets the maximum number of tokens to generate.
     *
     * @since 0.1.0
     *
     * @param int $maxTokens The maximum number of tokens.
     * @return self
     */
    public function usingMaxTokens(int $maxTokens): self
    {
        $this->modelConfig->setMaxTokens($maxTokens);
        return $this;
    }

    /**
     * Sets the temperature for generation.
     *
     * @since 0.1.0
     *
     * @param float $temperature The temperature value.
     * @return self
     */
    public function usingTemperature(float $temperature): self
    {
        $this->modelConfig->setTemperature($temperature);
        return $this;
    }

    /**
     * Sets the top-p value for generation.
     *
     * @since 0.1.0
     *
     * @param float $topP The top-p value.
     * @return self
     */
    public function usingTopP(float $topP): self
    {
        $this->modelConfig->setTopP($topP);
        return $this;
    }

    /**
     * Sets the top-k value for generation.
     *
     * @since 0.1.0
     *
     * @param int $topK The top-k value.
     * @return self
     */
    public function usingTopK(int $topK): self
    {
        $this->modelConfig->setTopK($topK);
        return $this;
    }

    /**
     * Sets stop sequences for generation.
     *
     * @since 0.1.0
     *
     * @param string ...$stopSequences The stop sequences.
     * @return self
     */
    public function usingStopSequences(string ...$stopSequences): self
    {
        $this->modelConfig->setStopSequences($stopSequences);
        return $this;
    }

    /**
     * Sets the number of candidates to generate.
     *
     * @since 0.1.0
     *
     * @param int $candidateCount The number of candidates.
     * @return self
     */
    public function usingCandidateCount(int $candidateCount): self
    {
        $this->modelConfig->setCandidateCount($candidateCount);
        return $this;
    }

    /**
     * Sets the function declarations available to the model.
     *
     * @since 0.1.0
     *
     * @param FunctionDeclaration ...$functionDeclarations The function declarations.
     * @return self
     */
    public function usingFunctionDeclarations(FunctionDeclaration ...$functionDeclarations): self
    {
        $this->modelConfig->setFunctionDeclarations($functionDeclarations);
        return $this;
    }

    /**
     * Enables automatic resolution of function calls during text generation.
     *
     * When a resolver is set, the text generation methods run a resolution
     * loop instead of a single request. Each round executes the function calls
     * requested by the model through the resolver, appends the results to the
     * conversation, and requests a follow-up response. The loop ends when the
     * model produces a response without function calls, when the model response
     * contains incomplete function calls, when the resolver cannot resolve a
     * requested call (the caller gets that response back to handle it), or when
     * the maximum number of rounds is reached.
     *
     * Resolution follows the first response candidate and only applies to text
     * generation. Other capabilities ignore the resolver. When more than one
     * candidate is requested, the other candidates are not followed, and the
     * final result only contains the candidates of the last round. Token usage
     * is aggregated across all rounds. Details about the loop are exposed
     * under the {@see self::KEY_FUNCTION_CALL_RESOLUTION} key of the
     * additional data of the final result, including the number of rounds,
     * the stop reason, the resolved calls, and the full conversation.
     *
     * Follow-up rounds send the full conversation, so the model must support
     * chat history. This capability is added to the requirements when a model
     * is discovered. An explicitly set model is used as is, like for every
     * other requirement.
     *
     * Each round dispatches its own {@see BeforeGenerateResultEvent} and
     * {@see AfterGenerateResultEvent} with the messages and result of that
     * round. No event is dispatched for the final aggregated result.
     *
     * When the loop stops early, the final response usually contains function
     * calls and no text. Use {@see self::generateTextResult()} to receive that
     * response, since {@see self::generateText()} throws when the response has
     * no text.
     *
     * The maximum number of rounds can be configured with
     * {@see self::usingMaxFunctionCallIterations()}.
     *
     * @since n.e.x.t
     *
     * @param FunctionCallResolverInterface $functionCallResolver The resolver executing function calls.
     * @return self
     */
    public function usingFunctionCallResolver(FunctionCallResolverInterface $functionCallResolver): self
    {
        $this->functionCallResolver = $functionCallResolver;
        return $this;
    }

    /**
     * Sets the maximum number of function call resolution rounds.
     *
     * Each round executes the function calls from one model response and
     * requests a follow-up response. Only relevant when a resolver is set with
     * {@see self::usingFunctionCallResolver()}. Default 5.
     *
     * @since n.e.x.t
     *
     * @param int $maxIterations The maximum number of resolution rounds.
     * @return self
     * @throws InvalidArgumentException If the maximum number of iterations is less than 1.
     */
    public function usingMaxFunctionCallIterations(int $maxIterations): self
    {
        if ($maxIterations < 1) {
            throw new InvalidArgumentException(
                'The maximum number of function call resolution iterations must be at least 1.'
            );
        }

        $this->maxFunctionCallIterations = $maxIterations;
        return $this;
    }

    /**
     * Sets the presence penalty for generation.
     *
     * @since 0.1.0
     *
     * @param float $presencePenalty The presence penalty value.
     * @return self
     */
    public function usingPresencePenalty(float $presencePenalty): self
    {
        $this->modelConfig->setPresencePenalty($presencePenalty);
        return $this;
    }

    /**
     * Sets the frequency penalty for generation.
     *
     * @since 0.1.0
     *
     * @param float $frequencyPenalty The frequency penalty value.
     * @return self
     */
    public function usingFrequencyPenalty(float $frequencyPenalty): self
    {
        $this->modelConfig->setFrequencyPenalty($frequencyPenalty);
        return $this;
    }

    /**
     * Sets the web search configuration.
     *
     * @since 0.1.0
     *
     * @param WebSearch $webSearch The web search configuration.
     * @return self
     */
    public function usingWebSearch(WebSearch $webSearch): self
    {
        $this->modelConfig->setWebSearch($webSearch);
        return $this;
    }

    /**
     * Sets the top log probabilities configuration.
     *
     * If $topLogprobs is null, enables log probabilities.
     * If $topLogprobs has a value, enables log probabilities and sets the number of top log probabilities to return.
     *
     * @since 0.1.0
     *
     * @param int|null $topLogprobs The number of top log probabilities to return, or null to enable log probabilities.
     * @return self
     */
    public function usingTopLogprobs(?int $topLogprobs = null): self
    {
        // Always enable log probabilities
        $this->modelConfig->setLogprobs(true);

        // If a specific number is provided, set it
        if ($topLogprobs !== null) {
            $this->modelConfig->setTopLogprobs($topLogprobs);
        }

        return $this;
    }

    /**
     * Sets the output MIME type.
     *
     * @since 0.1.0
     *
     * @param string $mimeType The MIME type.
     * @return self
     */
    public function asOutputMimeType(string $mimeType): self
    {
        $this->modelConfig->setOutputMimeType($mimeType);
        return $this;
    }

    /**
     * Sets the output schema.
     *
     * @since 0.1.0
     *
     * @param array<string, mixed> $schema The output schema.
     * @return self
     */
    public function asOutputSchema(array $schema): self
    {
        $this->modelConfig->setOutputSchema($schema);
        return $this;
    }

    /**
     * Sets the output modalities.
     *
     * @since 0.1.0
     *
     * @param ModalityEnum ...$modalities The output modalities.
     * @return self
     */
    public function asOutputModalities(ModalityEnum ...$modalities): self
    {
        $this->modelConfig->setOutputModalities($modalities);
        return $this;
    }

    /**
     * Sets the output file type.
     *
     * @since 0.1.0
     *
     * @param FileTypeEnum $fileType The output file type.
     * @return self
     */
    public function asOutputFileType(FileTypeEnum $fileType): self
    {
        $this->modelConfig->setOutputFileType($fileType);
        return $this;
    }

    /**
     * Sets the output media orientation.
     *
     * @since 1.3.0
     *
     * @param MediaOrientationEnum $orientation The output media orientation.
     * @return self
     */
    public function asOutputMediaOrientation(MediaOrientationEnum $orientation): self
    {
        $this->modelConfig->setOutputMediaOrientation($orientation);
        return $this;
    }

    /**
     * Sets the output media aspect ratio.
     *
     * If set, this supersedes the output media orientation, as it is a more
     * specific configuration.
     *
     * @since 1.3.0
     *
     * @param string $aspectRatio The aspect ratio (e.g. "16:9", "3:2").
     * @return self
     */
    public function asOutputMediaAspectRatio(string $aspectRatio): self
    {
        $this->modelConfig->setOutputMediaAspectRatio($aspectRatio);
        return $this;
    }

    /**
     * Sets the output speech voice.
     *
     * @since 1.3.0
     *
     * @param string $voice The output speech voice.
     * @return self
     */
    public function asOutputSpeechVoice(string $voice): self
    {
        $this->modelConfig->setOutputSpeechVoice($voice);
        return $this;
    }

    /**
     * Configures the prompt for JSON response output.
     *
     * @since 0.1.0
     *
     * @param array<string, mixed>|null $schema Optional JSON schema.
     * @return self
     */
    public function asJsonResponse(?array $schema = null): self
    {
        $this->asOutputMimeType('application/json');
        if ($schema !== null) {
            $this->asOutputSchema($schema);
        }
        return $this;
    }


    /**
     * Infers the capability from configured output modalities.
     *
     * @since 0.1.0
     *
     * @return CapabilityEnum The inferred capability.
     * @throws RuntimeException If the output modality is not supported.
     */
    private function inferCapabilityFromOutputModalities(): CapabilityEnum
    {
        // Get the configured output modalities
        $outputModalities = $this->modelConfig->getOutputModalities();

        // Default to text if no output modality is specified
        if ($outputModalities === null || empty($outputModalities)) {
            return CapabilityEnum::textGeneration();
        }

        // Multi-modal output (multiple modalities) defaults to text generation. This is temporary
        // as a multi-modal interface will be implemented in the future.
        if (count($outputModalities) > 1) {
            return CapabilityEnum::textGeneration();
        }

        // Infer capability from single output modality
        $outputModality = $outputModalities[0];

        if ($outputModality->isText()) {
            return CapabilityEnum::textGeneration();
        } elseif ($outputModality->isImage()) {
            return CapabilityEnum::imageGeneration();
        } elseif ($outputModality->isAudio()) {
            return CapabilityEnum::speechGeneration();
        } elseif ($outputModality->isVideo()) {
            return CapabilityEnum::videoGeneration();
        } else {
            // For unsupported modalities, provide a clear error message
            throw new RuntimeException(
                sprintf('Output modality "%s" is not yet supported.', $outputModality->value)
            );
        }
    }

    /**
     * Infers the capability from a model's implemented interfaces.
     *
     * @since 0.1.0
     *
     * @param ModelInterface $model The model to infer capability from.
     * @return CapabilityEnum|null The inferred capability, or null if none can be inferred.
     */
    private function inferCapabilityFromModelInterfaces(ModelInterface $model): ?CapabilityEnum
    {
        // Check model interfaces in order of preference
        if ($model instanceof TextGenerationModelInterface) {
            return CapabilityEnum::textGeneration();
        }
        if ($model instanceof ImageGenerationModelInterface) {
            return CapabilityEnum::imageGeneration();
        }
        if ($model instanceof TextToSpeechConversionModelInterface) {
            return CapabilityEnum::textToSpeechConversion();
        }
        if ($model instanceof SpeechGenerationModelInterface) {
            return CapabilityEnum::speechGeneration();
        }
        if ($model instanceof VideoGenerationModelInterface) {
            return CapabilityEnum::videoGeneration();
        }
        // No supported interface found
        return null;
    }

    /**
     * Checks if the current prompt is supported by the selected model.
     *
     * @since 0.1.0
     * @since 0.3.0 Method visibility changed to public.
     *
     * @param CapabilityEnum|null $capability Optional capability to check support for.
     * @return bool True if supported, false otherwise.
     */
    public function isSupported(?CapabilityEnum $capability = null): bool
    {
        // If no intended capability provided, infer from output modalities
        if ($capability === null) {
            // First try to infer from a specific model if one is set
            $model = $this->modelResolver->getModel();
            if ($model !== null) {
                $inferredCapability = $this->inferCapabilityFromModelInterfaces($model);
                if ($inferredCapability !== null) {
                    $capability = $inferredCapability;
                }
            }

            // If still no capability, infer from output modalities
            if ($capability === null) {
                $capability = $this->inferCapabilityFromOutputModalities();
            }
        }

        // Build requirements with the specified capability
        $requirements = $this->buildModelRequirements($capability);

        return $this->modelResolver->isSupported($requirements);
    }

    /**
     * Checks if the prompt is supported for text generation.
     *
     * @since 0.1.0
     *
     * @return bool True if text generation is supported.
     */
    public function isSupportedForTextGeneration(): bool
    {
        return $this->isSupported(CapabilityEnum::textGeneration());
    }

    /**
     * Checks if the prompt is supported for image generation.
     *
     * @since 0.1.0
     *
     * @return bool True if image generation is supported.
     */
    public function isSupportedForImageGeneration(): bool
    {
        return $this->isSupported(CapabilityEnum::imageGeneration());
    }

    /**
     * Checks if the prompt is supported for text to speech conversion.
     *
     * @since 0.1.0
     *
     * @return bool True if text to speech conversion is supported.
     */
    public function isSupportedForTextToSpeechConversion(): bool
    {
        return $this->isSupported(CapabilityEnum::textToSpeechConversion());
    }

    /**
     * Checks if the prompt is supported for video generation.
     *
     * @since 0.1.0
     *
     * @return bool True if video generation is supported.
     */
    public function isSupportedForVideoGeneration(): bool
    {
        return $this->isSupported(CapabilityEnum::videoGeneration());
    }

    /**
     * Checks if the prompt is supported for speech generation.
     *
     * @since 0.1.0
     *
     * @return bool True if speech generation is supported.
     */
    public function isSupportedForSpeechGeneration(): bool
    {
        return $this->isSupported(CapabilityEnum::speechGeneration());
    }

    /**
     * Checks if the prompt is supported for music generation.
     *
     * @since 0.1.0
     *
     * @return bool True if music generation is supported.
     */
    public function isSupportedForMusicGeneration(): bool
    {
        return $this->isSupported(CapabilityEnum::musicGeneration());
    }

    /**
     * Checks if the prompt is supported for embedding generation.
     *
     * @since 0.1.0
     *
     * @return bool True if embedding generation is supported.
     */
    public function isSupportedForEmbeddingGeneration(): bool
    {
        return $this->isSupported(CapabilityEnum::embeddingGeneration());
    }

    /**
     * Generates a result from the prompt.
     *
     * This is the primary execution method that generates a result (containing
     * potentially multiple candidates) based on the specified capability or
     * the configured output modality.
     *
     * @since 0.1.0
     *
     * @param CapabilityEnum|null $capability Optional capability to use for generation.
     *                                        If null, capability is inferred from output modality.
     * @return GenerativeAiResult The generated result containing candidates.
     * @throws InvalidArgumentException If the prompt or model validation fails.
     * @throws RuntimeException If the model doesn't support the required capability.
     */
    public function generateResult(?CapabilityEnum $capability = null): GenerativeAiResult
    {
        $this->validateMessages();

        // If capability is not provided, infer it
        if ($capability === null) {
            // First try to infer from a specific model if one is set
            $setModel = $this->modelResolver->getModel();
            if ($setModel !== null) {
                $inferredCapability = $this->inferCapabilityFromModelInterfaces($setModel);
                if ($inferredCapability !== null) {
                    $capability = $inferredCapability;
                }
            }

            // If still no capability, infer from output modalities
            if ($capability === null) {
                $capability = $this->inferCapabilityFromOutputModalities();
            }
        }

        $model = $this->getConfiguredModel($capability);

        $result = $this->executeGenerationRound($model, $capability, $this->messages);

        // Run the function call resolution loop if a resolver is configured.
        if ($this->functionCallResolver !== null && $capability->isTextGeneration()) {
            $result = $this->resolveFunctionCalls($model, $capability, $result);
        }

        return $result;
    }

    /**
     * Executes a single generation round, dispatching lifecycle events.
     *
     * @since n.e.x.t
     *
     * @param ModelInterface $model The model to use for generation.
     * @param CapabilityEnum $capability The capability to use.
     * @param list<Message> $messages The messages to send.
     * @return GenerativeAiResult The generated result.
     * @throws RuntimeException If the model doesn't support the required capability.
     */
    private function executeGenerationRound(
        ModelInterface $model,
        CapabilityEnum $capability,
        array $messages
    ): GenerativeAiResult {
        // Dispatch BeforeGenerateResultEvent
        $this->dispatchEvent(
            new BeforeGenerateResultEvent($messages, $model, $capability)
        );

        // Route to the appropriate generation method based on capability
        $result = $this->executeModelGeneration($model, $capability, $messages);

        // Dispatch AfterGenerateResultEvent
        $this->dispatchEvent(
            new AfterGenerateResultEvent($messages, $model, $capability, $result)
        );

        return $result;
    }

    /**
     * Runs the function call resolution loop on a generated result.
     *
     * Each round executes the function calls requested by the model through
     * the configured resolver, appends the model response and the function
     * responses to a copy of the conversation, and requests a follow-up
     * response. See {@see self::usingFunctionCallResolver()} for the
     * termination conditions. The builder's own message list is not modified.
     *
     * The returned result carries the aggregated token usage of all rounds and
     * exposes details about the loop under the
     * {@see self::KEY_FUNCTION_CALL_RESOLUTION} key of its additional data.
     *
     * @since n.e.x.t
     *
     * @param ModelInterface $model The resolved model to use for follow-up rounds.
     * @param CapabilityEnum $capability The capability in use.
     * @param GenerativeAiResult $result The result of the initial request.
     * @return GenerativeAiResult The final result.
     */
    private function resolveFunctionCalls(
        ModelInterface $model,
        CapabilityEnum $capability,
        GenerativeAiResult $result
    ): GenerativeAiResult {
        /** @var FunctionCallResolverInterface $resolver */
        $resolver = $this->functionCallResolver;

        $messages = $this->messages;
        $rounds = 0;
        $tokenUsage = $result->getTokenUsage();
        $resolvedCalls = [];
        $stopReason = self::STOP_REASON_COMPLETED;

        while (true) {
            $candidate = $result->getCandidates()[0];
            $message = $candidate->getMessage();
            $functionCalls = $this->getFunctionCalls($message);

            if (empty($functionCalls)) {
                break;
            }

            if ($rounds >= $this->maxFunctionCallIterations) {
                $stopReason = self::STOP_REASON_MAX_ITERATIONS;
                break;
            }

            if (
                !$candidate->getFinishReason()->isToolCalls() ||
                !$this->areFunctionCallsComplete($functionCalls)
            ) {
                $stopReason = self::STOP_REASON_INCOMPLETE_FUNCTION_CALLS;
                break;
            }

            /*
             * Check all calls before executing any, so that a round is either
             * fully executed or handed back to the caller untouched.
             */
            foreach ($functionCalls as $functionCall) {
                if (!$resolver->canResolve($functionCall)) {
                    $stopReason = self::STOP_REASON_UNRESOLVED_FUNCTION_CALLS;
                    break 2;
                }
            }

            $responseParts = [];
            foreach ($functionCalls as $functionCall) {
                $functionResponse = $resolver->resolve($functionCall);
                $responseParts[] = new MessagePart($functionResponse);
                $resolvedCalls[] = [
                    'id' => $functionCall->getId(),
                    'name' => $functionCall->getName(),
                ];
            }

            $messages[] = $message;
            $messages[] = new UserMessage($responseParts);
            $rounds++;

            $result = $this->executeGenerationRound($model, $capability, $messages);
            $tokenUsage = $this->aggregateTokenUsage($tokenUsage, $result->getTokenUsage());
        }

        $messages[] = $result->toMessage();

        $additionalData = $result->getAdditionalData();
        $additionalData[self::KEY_FUNCTION_CALL_RESOLUTION] = [
            'rounds' => $rounds,
            'stopReason' => $stopReason,
            'resolvedCalls' => $resolvedCalls,
            'messages' => array_map(
                static function (Message $message): array {
                    return $message->toArray();
                },
                $messages
            ),
        ];

        return new GenerativeAiResult(
            $result->getId(),
            $result->getCandidates(),
            $tokenUsage,
            $result->getProviderMetadata(),
            $result->getModelMetadata(),
            $additionalData
        );
    }

    /**
     * Retrieves the function calls contained in a message.
     *
     * @since n.e.x.t
     *
     * @param Message $message The message to inspect.
     * @return list<FunctionCall> The function calls in the message.
     */
    private function getFunctionCalls(Message $message): array
    {
        $functionCalls = [];

        foreach ($message->getParts() as $part) {
            if ($part->getType()->isFunctionCall()) {
                $functionCall = $part->getFunctionCall();
                if ($functionCall instanceof FunctionCall) {
                    $functionCalls[] = $functionCall;
                }
            }
        }

        return $functionCalls;
    }

    /**
     * Checks whether all function calls contain the data required for execution.
     *
     * Function call IDs are provider-specific and therefore optional, but a
     * non-empty function name is always required to safely resolve a call.
     *
     * @since n.e.x.t
     *
     * @param list<FunctionCall> $functionCalls The function calls to check.
     * @return bool True if every function call is complete, false otherwise.
     */
    private function areFunctionCallsComplete(array $functionCalls): bool
    {
        foreach ($functionCalls as $functionCall) {
            $name = $functionCall->getName();
            if ($name === null || trim($name) === '') {
                return false;
            }
        }

        return true;
    }

    /**
     * Adds up two token usage objects.
     *
     * A missing thought token count counts as zero, since providers omit it
     * when no thinking happened.
     *
     * @since n.e.x.t
     *
     * @param TokenUsage $total The running total.
     * @param TokenUsage $addition The usage to add.
     * @return TokenUsage The combined token usage.
     */
    private function aggregateTokenUsage(TokenUsage $total, TokenUsage $addition): TokenUsage
    {
        $thoughtTokens = null;
        if ($total->getThoughtTokens() !== null || $addition->getThoughtTokens() !== null) {
            $thoughtTokens = (int) $total->getThoughtTokens() + (int) $addition->getThoughtTokens();
        }

        return new TokenUsage(
            $total->getPromptTokens() + $addition->getPromptTokens(),
            $total->getCompletionTokens() + $addition->getCompletionTokens(),
            $total->getTotalTokens() + $addition->getTotalTokens(),
            $thoughtTokens
        );
    }

    /**
     * Executes the model generation based on capability.
     *
     * @since 0.4.0
     *
     * @param ModelInterface $model The model to use for generation.
     * @param CapabilityEnum $capability The capability to use.
     * @param list<Message> $messages The messages to send.
     * @return GenerativeAiResult The generated result.
     * @throws RuntimeException If the model doesn't support the required capability.
     */
    private function executeModelGeneration(
        ModelInterface $model,
        CapabilityEnum $capability,
        array $messages
    ): GenerativeAiResult {
        if ($capability->isTextGeneration()) {
            if (!$model instanceof TextGenerationModelInterface) {
                throw new RuntimeException(
                    sprintf(
                        'Model "%s" does not support text generation.',
                        $model->metadata()->getId()
                    )
                );
            }
            return $model->generateTextResult($messages);
        }

        if ($capability->isImageGeneration()) {
            if (!$model instanceof ImageGenerationModelInterface) {
                throw new RuntimeException(
                    sprintf(
                        'Model "%s" does not support image generation.',
                        $model->metadata()->getId()
                    )
                );
            }
            return $model->generateImageResult($messages);
        }

        if ($capability->isTextToSpeechConversion()) {
            if (!$model instanceof TextToSpeechConversionModelInterface) {
                throw new RuntimeException(
                    sprintf(
                        'Model "%s" does not support text-to-speech conversion.',
                        $model->metadata()->getId()
                    )
                );
            }
            return $model->convertTextToSpeechResult($messages);
        }

        if ($capability->isSpeechGeneration()) {
            if (!$model instanceof SpeechGenerationModelInterface) {
                throw new RuntimeException(
                    sprintf(
                        'Model "%s" does not support speech generation.',
                        $model->metadata()->getId()
                    )
                );
            }
            return $model->generateSpeechResult($messages);
        }

        if ($capability->isVideoGeneration()) {
            if (!$model instanceof VideoGenerationModelInterface) {
                throw new RuntimeException(
                    sprintf(
                        'Model "%s" does not support video generation.',
                        $model->metadata()->getId()
                    )
                );
            }
            return $model->generateVideoResult($messages);
        }

        // TODO: Add support for other capabilities when interfaces are available
        throw new RuntimeException(
            sprintf('Capability "%s" is not yet supported for generation.', $capability->value)
        );
    }

    /**
     * Generates a text result from the prompt.
     *
     * @since 0.1.0
     *
     * @return GenerativeAiResult The generated result containing text candidates.
     * @throws InvalidArgumentException If the prompt or model validation fails.
     * @throws RuntimeException If the model doesn't support text generation.
     */
    public function generateTextResult(): GenerativeAiResult
    {
        // Include text in output modalities
        $this->includeOutputModalities(ModalityEnum::text());

        // Generate and return the result with text generation capability
        return $this->generateResult(CapabilityEnum::textGeneration());
    }

    /**
     * Generates an image result from the prompt.
     *
     * @since 0.1.0
     *
     * @return GenerativeAiResult The generated result containing image candidates.
     * @throws InvalidArgumentException If the prompt or model validation fails.
     * @throws RuntimeException If the model doesn't support image generation.
     */
    public function generateImageResult(): GenerativeAiResult
    {
        // Include image in output modalities
        $this->includeOutputModalities(ModalityEnum::image());

        // Generate and return the result with image generation capability
        return $this->generateResult(CapabilityEnum::imageGeneration());
    }

    /**
     * Generates a speech result from the prompt.
     *
     * @since 0.1.0
     *
     * @return GenerativeAiResult The generated result containing speech audio candidates.
     * @throws InvalidArgumentException If the prompt or model validation fails.
     * @throws RuntimeException If the model doesn't support speech generation.
     */
    public function generateSpeechResult(): GenerativeAiResult
    {
        // Include audio in output modalities
        $this->includeOutputModalities(ModalityEnum::audio());

        // Generate and return the result with speech generation capability
        return $this->generateResult(CapabilityEnum::speechGeneration());
    }

    /**
     * Converts text to speech and returns the result.
     *
     * @since 0.1.0
     *
     * @return GenerativeAiResult The generated result containing speech audio candidates.
     * @throws InvalidArgumentException If the prompt or model validation fails.
     * @throws RuntimeException If the model doesn't support text-to-speech conversion.
     */
    public function convertTextToSpeechResult(): GenerativeAiResult
    {
        // Include audio in output modalities
        $this->includeOutputModalities(ModalityEnum::audio());

        // Generate and return the result with text-to-speech conversion capability
        return $this->generateResult(CapabilityEnum::textToSpeechConversion());
    }

    /**
     * Generates a video result from the prompt.
     *
     * @since 1.3.0
     *
     * @return GenerativeAiResult The generated result containing video candidates.
     * @throws InvalidArgumentException If the prompt or model validation fails.
     * @throws RuntimeException If the model doesn't support video generation.
     */
    public function generateVideoResult(): GenerativeAiResult
    {
        // Include video in output modalities
        $this->includeOutputModalities(ModalityEnum::video());

        // Generate and return the result with video generation capability
        return $this->generateResult(CapabilityEnum::videoGeneration());
    }

    /**
     * Generates text from the prompt.
     *
     * When a function call resolver is set and the resolution loop stops
     * early, the final response may contain no text. Use
     * {@see self::generateTextResult()} to handle that case.
     *
     * @since 0.1.0
     *
     * @return string The generated text.
     * @throws InvalidArgumentException If the prompt or model validation fails.
     * @throws RuntimeException If the final response contains no text.
     */
    public function generateText(): string
    {
        return $this->generateTextResult()->toText();
    }

    /**
     * Generates multiple text candidates from the prompt.
     *
     * When a function call resolver is set and the resolution loop stops
     * early, the final response may contain no text, and candidates without
     * text are skipped. Use {@see self::generateTextResult()} to handle that
     * case.
     *
     * @since 0.1.0
     *
     * @param int|null $candidateCount The number of candidates to generate.
     * @return list<string> The generated texts.
     * @throws InvalidArgumentException If the prompt or model validation fails.
     */
    public function generateTexts(?int $candidateCount = null): array
    {
        if ($candidateCount !== null) {
            $this->usingCandidateCount($candidateCount);
        }

        // Generate text result
        return $this->generateTextResult()->toTexts();
    }

    /**
     * Generates an image from the prompt.
     *
     * @since 0.1.0
     *
     * @return File The generated image file.
     * @throws InvalidArgumentException If the prompt or model validation fails.
     * @throws RuntimeException If no image is generated.
     */
    public function generateImage(): File
    {
        return $this->generateImageResult()->toFile();
    }

    /**
     * Generates multiple images from the prompt.
     *
     * @since 0.1.0
     *
     * @param int|null $candidateCount The number of images to generate.
     * @return list<File> The generated image files.
     * @throws InvalidArgumentException If the prompt or model validation fails.
     * @throws RuntimeException If no images are generated.
     */
    public function generateImages(?int $candidateCount = null): array
    {
        if ($candidateCount !== null) {
            $this->usingCandidateCount($candidateCount);
        }

        return $this->generateImageResult()->toFiles();
    }

    /**
     * Converts text to speech.
     *
     * @since 0.1.0
     *
     * @return File The generated speech audio file.
     * @throws InvalidArgumentException If the prompt or model validation fails.
     * @throws RuntimeException If no audio is generated.
     */
    public function convertTextToSpeech(): File
    {
        return $this->convertTextToSpeechResult()->toFile();
    }

    /**
     * Converts text to multiple speech outputs.
     *
     * @since 0.1.0
     *
     * @param int|null $candidateCount The number of speech outputs to generate.
     * @return list<File> The generated speech audio files.
     * @throws InvalidArgumentException If the prompt or model validation fails.
     * @throws RuntimeException If no audio is generated.
     */
    public function convertTextToSpeeches(?int $candidateCount = null): array
    {
        if ($candidateCount !== null) {
            $this->usingCandidateCount($candidateCount);
        }

        return $this->convertTextToSpeechResult()->toFiles();
    }

    /**
     * Generates speech from the prompt.
     *
     * @since 0.1.0
     *
     * @return File The generated speech audio file.
     * @throws InvalidArgumentException If the prompt or model validation fails.
     * @throws RuntimeException If no audio is generated.
     */
    public function generateSpeech(): File
    {
        return $this->generateSpeechResult()->toFile();
    }

    /**
     * Generates multiple speech outputs from the prompt.
     *
     * @since 0.1.0
     *
     * @param int|null $candidateCount The number of speech outputs to generate.
     * @return list<File> The generated speech audio files.
     * @throws InvalidArgumentException If the prompt or model validation fails.
     * @throws RuntimeException If no audio is generated.
     */
    public function generateSpeeches(?int $candidateCount = null): array
    {
        if ($candidateCount !== null) {
            $this->usingCandidateCount($candidateCount);
        }

        return $this->generateSpeechResult()->toFiles();
    }

    /**
     * Generates a video from the prompt.
     *
     * @since 1.3.0
     *
     * @return File The generated video file.
     * @throws InvalidArgumentException If the prompt or model validation fails.
     * @throws RuntimeException If no video is generated.
     */
    public function generateVideo(): File
    {
        return $this->generateVideoResult()->toFile();
    }

    /**
     * Generates multiple videos from the prompt.
     *
     * @since 1.3.0
     *
     * @param int|null $candidateCount The number of videos to generate.
     * @return list<File> The generated video files.
     * @throws InvalidArgumentException If the prompt or model validation fails.
     * @throws RuntimeException If no videos are generated.
     */
    public function generateVideos(?int $candidateCount = null): array
    {
        if ($candidateCount !== null) {
            $this->usingCandidateCount($candidateCount);
        }

        return $this->generateVideoResult()->toFiles();
    }

    /**
     * Appends a MessagePart to the messages array.
     *
     * If the last message has a user role, the part is added to it.
     * Otherwise, a new UserMessage is created with the part.
     *
     * @since 0.1.0
     *
     * @param MessagePart $part The part to append.
     * @return void
     */
    protected function appendPartToMessages(MessagePart $part): void
    {
        $lastMessage = end($this->messages);

        if ($lastMessage instanceof Message && $lastMessage->getRole()->isUser()) {
            // Replace the last message with a new one containing the appended part
            array_pop($this->messages);
            $this->messages[] = $lastMessage->withPart($part);
            return;
        }

        // Create new UserMessage with the part
        $this->messages[] = new UserMessage([$part]);
    }

    /**
     * Gets the model to use for generation.
     *
     * If a model has been explicitly set, validates it meets requirements and returns it.
     * Otherwise, finds a suitable model based on the prompt requirements.
     *
     * @since 0.1.0
     *
     * @param CapabilityEnum $capability The capability the model will be using.
     * @return ModelInterface The model to use.
     * @throws InvalidArgumentException If no suitable model is found or set model doesn't meet requirements.
     */
    private function getConfiguredModel(CapabilityEnum $capability): ModelInterface
    {
        $requirements = $this->buildModelRequirements($capability);

        return $this->modelResolver->resolve($requirements, $this->modelConfig, 'prompt');
    }

    /**
     * Builds the model requirements for the prompt's complete execution flow.
     *
     * @since n.e.x.t
     *
     * @param CapabilityEnum $capability The capability the model will be using.
     * @return ModelRequirements The requirements for model selection.
     */
    private function buildModelRequirements(CapabilityEnum $capability): ModelRequirements
    {
        $requirements = ModelRequirements::fromPromptData($capability, $this->messages, $this->modelConfig);

        if ($this->functionCallResolver !== null && $capability->isTextGeneration()) {
            $requirements = $requirements->withRequiredCapability(CapabilityEnum::chatHistory());
        }

        return $requirements;
    }

    /**
     * Parses various input types into a Message with the given role.
     *
     * @since 0.1.0
     *
     * @param mixed $input The input to parse.
     * @param MessageRoleEnum $defaultRole The role for the message if not specified by input.
     * @return Message The parsed message.
     * @throws InvalidArgumentException If the input type is not supported or results in empty message.
     */
    private function parseMessage($input, MessageRoleEnum $defaultRole): Message
    {
        // Handle Message input directly
        if ($input instanceof Message) {
            return $input;
        }

        // Handle single MessagePart
        if ($input instanceof MessagePart) {
            return new Message($defaultRole, [$input]);
        }

        // Handle string input
        if (is_string($input)) {
            if (trim($input) === '') {
                throw new InvalidArgumentException('Cannot create a message from an empty string.');
            }
            return new Message($defaultRole, [new MessagePart($input)]);
        }

        // Handle array input
        if (!is_array($input)) {
            throw new InvalidArgumentException(
                'Input must be a string, MessagePart, MessagePartArrayShape, ' .
                'a list of string|MessagePart|MessagePartArrayShape, or a Message instance.'
            );
        }

        // Handle MessageArrayShape input
        if (Message::isArrayShape($input)) {
            return Message::fromArray($input);
        }

        // Check if it's a MessagePartArrayShape
        if (MessagePart::isArrayShape($input)) {
            return new Message($defaultRole, [MessagePart::fromArray($input)]);
        }

        // It should be a list of string|MessagePart|MessagePartArrayShape
        if (!array_is_list($input)) {
            throw new InvalidArgumentException('Array input must be a list array.');
        }

        // Empty array check
        if (empty($input)) {
            throw new InvalidArgumentException('Cannot create a message from an empty array.');
        }

        $parts = [];
        foreach ($input as $item) {
            if (is_string($item)) {
                $parts[] = new MessagePart($item);
            } elseif ($item instanceof MessagePart) {
                $parts[] = $item;
            } elseif (is_array($item) && MessagePart::isArrayShape($item)) {
                $parts[] = MessagePart::fromArray($item);
            } else {
                throw new InvalidArgumentException(
                    'Array items must be strings, MessagePart instances, or MessagePartArrayShape.'
                );
            }
        }

        return new Message($defaultRole, $parts);
    }

    /**
     * Validates the messages array for prompt generation.
     *
     * Ensures that:
     * - The first message is a user message
     * - The last message is a user message
     * - The last message has parts
     *
     * @since 0.1.0
     *
     * @return void
     * @throws InvalidArgumentException If validation fails.
     */
    private function validateMessages(): void
    {
        // Work on a copy so reset() and end() do not change the property array's internal pointer.
        $messages = $this->messages;

        if (empty($messages)) {
            throw new InvalidArgumentException(
                'Cannot generate from an empty prompt. Add content using withText() or similar methods.'
            );
        }

        $firstMessage = reset($messages);
        if (!$firstMessage->getRole()->isUser()) {
            throw new InvalidArgumentException(
                'The first message must be from a user role, not from ' . $firstMessage->getRole()->value
            );
        }

        $lastMessage = end($messages);
        if (!$lastMessage->getRole()->isUser()) {
            throw new InvalidArgumentException(
                'The last message must be from a user role, not from ' . $lastMessage->getRole()->value
            );
        }

        if (empty($lastMessage->getParts())) {
            throw new InvalidArgumentException(
                'The last message must have content parts. Add content using withText() or similar methods.'
            );
        }
    }

    /**
     * Checks if the value is a list of Message objects.
     *
     * @since 0.1.0
     *
     * @param mixed $value The value to check.
     * @return bool True if the value is a list of Message objects.
     *
     * @phpstan-assert-if-true list<Message> $value
     */
    private function isMessagesList($value): bool
    {
        if (!is_array($value) || empty($value) || !array_is_list($value)) {
            return false;
        }

        // Check if all items are Messages
        foreach ($value as $item) {
            if (!($item instanceof Message)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Includes output modalities if not already present.
     *
     * Adds the given modalities to the output modalities list if they're not
     * already included. If output modalities is null, initializes it with
     * the given modalities.
     *
     * @since 0.1.0
     *
     * @param ModalityEnum ...$modalities The modalities to include.
     * @return void
     */
    private function includeOutputModalities(ModalityEnum ...$modalities): void
    {
        $existing = $this->modelConfig->getOutputModalities();

        // Initialize if null
        if ($existing === null) {
            $this->modelConfig->setOutputModalities($modalities);
            return;
        }

        // Build a set of existing modality values for O(1) lookup
        $existingValues = [];
        foreach ($existing as $existingModality) {
            $existingValues[$existingModality->value] = true;
        }

        // Add new modalities that don't exist
        $toAdd = [];
        foreach ($modalities as $modality) {
            if (!isset($existingValues[$modality->value])) {
                $toAdd[] = $modality;
            }
        }

        // Update if we have new modalities to add
        if (!empty($toAdd)) {
            $this->modelConfig->setOutputModalities(array_merge($existing, $toAdd));
        }
    }

    /**
     * Dispatches an event if an event dispatcher is registered.
     *
     * @since 0.4.0
     *
     * @param object $event The event to dispatch.
     * @return void
     */
    private function dispatchEvent(object $event): void
    {
        if ($this->eventDispatcher !== null) {
            $this->eventDispatcher->dispatch($event);
        }
    }
}
