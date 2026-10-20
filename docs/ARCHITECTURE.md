# Architecture

This document outlines the architecture for the PHP AI Client. It is critical that it meets all [requirements](./REQUIREMENTS.md).

## High-level API design

The architecture at a high level is heavily inspired by the [Vercel AI SDK](https://github.com/vercel/ai), which is widely used in the NodeJS ecosystem and one of the very few comprehensive AI client SDKs available.

The main additional aspect that the Vercel AI SDK does not cater for easily is for a developer to use AI in a way that the choice of provider remains with the user. To clarify with an example: Instead of "Generate text with Google's model `gemini-2.5-flash`", go with "Generate text using any provider model that supports text generation and multimodal input". In other words, there needs to be a mechanism that allows finding any configured model that supports the given set of required AI capabilities and options.

For the implementer facing API surface, two alternative APIs are available:

- A fluent API is used as the primary means of using the AI client SDK, for easy-to-read code by chaining declarative methods.
- A traditional method based API inspired by the Vercel AI SDK, which is more aligned with traditional WordPress patterns such as passing an array of arguments.

The fluent API is exposed through builders. Content generation (text, image, speech, video, ...) uses the `PromptBuilder`, while embedding generation uses a dedicated `EmbeddingBuilder`. Embeddings are kept on a separate builder because they transform inputs into vectors rather than generating a conversational response, so most of `PromptBuilder`'s prompt-oriented parameters (system instruction, temperature, output modalities, chat history, ...) do not apply.

The two builders differ fundamentally in how they arrive at a model:

- `PromptBuilder` **resolves** a model. If none is named, it discovers a suitable one across the configured providers, honoring model preferences and any provider constraint. This state and logic live on a `ModelResolver` owned by the builder, exposed through the shared `ModelResolutionTrait` (`usingModel()`, `usingModelPreference()`, `usingProvider()`, `usingRequestOptions()`).
- `EmbeddingBuilder` **verifies** a model, and never selects one. Embedding vectors are only comparable to other vectors produced by the same model, so a stored corpus is permanently bound to the model that created it; automatically choosing a model could silently invalidate existing vectors when the registered providers change. The model must be named via `usingModel()` or `usingProviderModel()`, and omitting it is an error. The builder then checks, before any request is made, that the model supports embedding generation, accepts the inputs' modalities, supports every configured option, and belongs to a configured provider.

Both builders accumulate model configuration through the shared `ModelConfigurationTrait`, which provides `usingModelConfig()`.

### Code examples

The following examples indicate how this SDK could eventually be used.

#### Generate text using any suitable model from any provider (most basic example)

##### Fluent API

```php
$text = AiClient::prompt('Write a 2-verse poem about PHP.')
    ->generateText();
```

##### Traditional API

```php
$text = AiClient::generateTextResult(
    'Write a 2-verse poem about PHP.'
)->toText();
```

#### Generate text using a Google model

##### Fluent API

```php
$text = AiClient::prompt('Write a 2-verse poem about PHP.')
    ->usingModel(Google::model('gemini-2.5-flash'))
    ->generateText();
```

##### Traditional API

```php
$text = AiClient::generateTextResult(
    'Write a 2-verse poem about PHP.',
    Google::model('gemini-2.5-flash')
)->toText();
```

#### Generate multiple text candidates using an Anthropic model

##### Fluent API

```php
$texts = AiClient::prompt('Write a 2-verse poem about PHP.')
    ->usingModel(Anthropic::model('claude-3.7-sonnet'))
    ->generateTexts(4);
```

##### Traditional API

```php
$texts = AiClient::generateTextResult(
    'Write a 2-verse poem about PHP.',
    Anthropic::model(
        'claude-3.7-sonnet',
        [OptionEnum::CANDIDATE_COUNT => 4]
    )
)->toTexts();
```

#### Generate an image using any suitable OpenAI model

##### Fluent API

```php
$imageFile = AiClient::prompt('Generate an illustration of the PHP elephant in the Caribbean sea.')
    ->usingProvider('openai')
    ->generateImage();
```

##### Traditional API

```php
$modelsMetadata = AiClient::defaultRegistry()->findProviderModelsMetadataForSupport(
    'openai',
    new ModelRequirements([CapabilityEnum::IMAGE_GENERATION])
);
$imageFile = AiClient::generateImageResult(
    'Generate an illustration of the PHP elephant in the Caribbean sea.',
    AiClient::defaultRegistry()->getProviderModel(
        'openai',
        $modelsMetadata[0]->getId()
    )
)->toImageFile();
```

#### Generate an image using any suitable model from any provider

##### Fluent API

```php
$imageFile = AiClient::prompt('Generate an illustration of the PHP elephant in the Caribbean sea.')
    ->generateImage();
```

##### Traditional API

```php
$providerModelsMetadata = AiClient::defaultRegistry()->findModelsMetadataForSupport(
    new ModelRequirements([CapabilityEnum::IMAGE_GENERATION])
);
$imageFile = AiClient::generateImageResult(
    'Generate an illustration of the PHP elephant in the Caribbean sea.',
    AiClient::defaultRegistry()->getProviderModel(
        $providerModelsMetadata[0]->getProvider()->getId(),
        $providerModelsMetadata[0]->getModels()[0]->getId()
    )
)->toImageFile();
```

#### Generate text using any suitable model from any provider

_Note: This does effectively the exact same as [the first code example](#generate-text-using-any-suitable-model-from-any-provider-most-basic-example), but more verbosely. In other words, if you omit the model parameter, the SDK will do this internally._

##### Fluent API

```php
$providerModelsMetadata = AiClient::defaultRegistry()->findModelsMetadataForSupport(
    new ModelRequirements([CapabilityEnum::TEXT_GENERATION])
);

$text = AiClient::prompt('Write a 2-verse poem about PHP.')
    ->withModel(
        AiClient::defaultRegistry()->getProviderModel(
            $providerModelsMetadata[0]->getProvider()->getId(),
            $providerModelsMetadata[0]->getModels()[0]->getId()
        )
    )
    ->generateText();
```

##### Traditional API

```php
$providerModelsMetadata = AiClient::defaultRegistry()->findModelsMetadataForSupport(
    new ModelRequirements([CapabilityEnum::TEXT_GENERATION])
);
$text = AiClient::generateTextResult(
    'Write a 2-verse poem about PHP.',
    AiClient::defaultRegistry()->getProviderModel(
        $providerModelsMetadata[0]->getProvider()->getId(),
        $providerModelsMetadata[0]->getModels()[0]->getId()
    )
)->toText();
```

#### Generate text with an image as additional input using any suitable model from any provider

_Note: Since this omits the model parameter, the SDK will automatically determine which models are suitable and use any of them, similar to [the first code example](#generate-text-using-any-suitable-model-from-any-provider-most-basic-example). Since it knows the input includes an image, it can internally infer that the model needs to not only support `CapabilityEnum::TEXT_GENERATION`, but also `OptionEnum::INPUT_MODALITIES => ['text', 'image']`._

##### Fluent API

```php
$text = AiClient::prompt('Generate alternative text for this image.')
    ->withInlineImage($base64Blob, 'image/png')
    ->generateText();
```

##### Traditional API

```php
$text = AiClient::generateTextResult(
    [
        [
            'text' => 'Generate alternative text for this image.',
        ],
        [
            'type' => 'file',
            'file' => [
                'fileType'   => 'inline',
                'mimeType'   => 'image/png',
                'base64Data' => '...', // Base64-encoded data blob.
            ],
        ],
    ]
)->toText();
```

_Note: `File::fromUrl()`, `File::fromDataUri()` and `File::fromBase64()` never touch the filesystem; use them for any string you did not write yourself. `File::fromLocalPath()` reads a file, and `new File($string)` still detects a local path for backward compatibility (deprecated), so neither should receive untrusted input. Array-shaped input accepts only `http(s)` URLs and base64 data, so a chat transcript from a client cannot reference files on the server._

#### Generate text with chat history using any suitable model from any provider

_Note: Similarly to the previous example, even without specifying the model here, the SDK will be able to infer required model capabilities because it can detect that multiple chat messages are passed. Therefore it will internally only consider models that support `CapabilityEnum::TEXT_GENERATION` as well as `CapabilityEnum::CHAT_HISTORY`._

##### Fluent API

```php
$text = AiClient::prompt()
    ->withHistory(
        new UserMessage('Do you spell it WordPress or Wordpress?'),
        new ModelMessage('The correct spelling is WordPress.'),
    )
    ->withText('Can you repeat that please?')
    ->generateText();
```

##### Traditional API

```php
$text = AiClient::generateTextResult(
    [
        [
            'role'  => MessageRoleEnum::USER,
            'parts' => ['text' => 'Do you spell it WordPress or Wordpress?'],
        ],
        [
            'role'  => MessageRoleEnum::MODEL,
            'parts' => ['text' => 'The correct spelling is WordPress.'],
        ],
        [
            'role'  => MessageRoleEnum::USER,
            'parts' => ['text' => 'Can you repeat that please?'],
        ],
    ]
)->toText();
```

#### Generate text with JSON output using any suitable model from any provider

_Note: Unlike the previous two examples, to require JSON output it is necessary to go the verbose route, since it is impossible for the SDK to detect whether you require JSON output purely from the prompt input. Therefore this code example contains the logic to manually search for suitable models and then use one of them for the task._

##### Fluent API

```php
$text = AiClient::prompt('Transform the following CSV content into a JSON array of row data.')
    ->asJsonResponse()
    ->usingOutputSchema([
        'type'  => 'array',
        'items' => [
            'type'       => 'object',
            'properties' => [
                'name' => [
                    'type' => 'string',
                ],
                'age'  => [
                    'type' => 'integer',
                ],
            ],
        ],
    ])
    ->generateText();
```

##### Traditional API

```php
$providerModelsMetadata = AiClient::defaultRegistry()->findModelsMetadataForSupport(
    new ModelRequirements(
        [CapabilityEnum::TEXT_GENERATION],
        [
            // Make sure the model supports JSON output as well as following a given schema.
            OptionEnum::OUTPUT_MIME_TYPE => 'application/json',
            OptionEnum::OUTPUT_SCHEMA    => true,
        ]
    )
);
$jsonString = AiClient::generateTextResult(
    'Transform the following CSV content into a JSON array of row data.',
    AiClient::defaultRegistry()->getProviderModel(
        $providerModelsMetadata[0]->getProvider()->getId(),
        $providerModelsMetadata[0]->getModels()[0]->getId(),
        [
            OptionEnum::OUTPUT_MIME_TYPE => 'application/json',
            OptionEnum::OUTPUT_SCHEMA    => [
                'type'  => 'array',
                'items' => [
                    'type'       => 'object',
                    'properties' => [
                        'name' => [
                            'type' => 'string',
                        ],
                        'age'  => [
                            'type' => 'integer',
                        ],
                    ],
                ],
            ],
        ]
    )
)->toText();
```

#### Generate an embedding using a specific model

_Note: Embeddings use the dedicated `EmbeddingBuilder` (via `AiClient::input()`) rather than the `PromptBuilder`. Each input is embedded independently, producing one embedding vector per input._

_Note: Unlike every other capability, embedding generation requires the model to be named. No model is selected automatically, because embeddings from different models are not comparable. The model may be given as a `[provider ID, model ID]` pair or as a model instance._

##### Fluent API

```php
// Single input.
$embedding = AiClient::input('PHP powers a large part of the web.')
    ->usingProviderModel('google', 'gemini-embedding-001')
    ->generateEmbedding();

// Multiple inputs, embedded as a batch.
$embeddings = AiClient::input([
        'PHP powers a large part of the web.',
        'WordPress makes publishing accessible.',
    ])
    ->usingModel(GoogleProvider::model('gemini-embedding-001'))
    ->generateEmbeddings();
```

##### Traditional API

```php
$embedding = AiClient::generateEmbedding(
    'PHP powers a large part of the web.',
    ['google', 'gemini-embedding-001']
);

$embeddings = AiClient::generateEmbeddings(
    [
        'PHP powers a large part of the web.',
        'WordPress makes publishing accessible.',
    ],
    ['google', 'gemini-embedding-001']
);
```

### Function declaration annotations

`FunctionDeclaration` accepts optional annotations for consumer-specific hints that do not belong to the function's parameter schema:

```php
$function = new FunctionDeclaration(
    'get_weather',
    'Gets the weather',
    null,
    ['deferredLoading' => true]
);

$annotations = $function->getAnnotations();
```

Annotations are an `array<string, mixed>` whose values should be JSON-serializable. The core SDK preserves annotations without interpreting their names or values. Providers and other consumers define the annotations they recognize and ignore unknown annotations. Provider-specific annotations should use namespaced keys or a nested provider-specific map to avoid collisions, and must not be blindly merged into provider requests.

Empty annotations are omitted from serialized declarations, preserving the existing shape for callers that do not use them. Missing annotations are restored as an empty array. Annotations are not authorization; applications must still validate tool execution.

### Preparing function parameter schemas for provider requests

`AbstractApiBasedModel::prepareFunctionParametersForRequest()` lets providers adjust tool input schemas before building a request. By default, it returns `$functionDeclaration->getParameters()`. Providers must call this protected method for each declaration to use it. The shared OpenAI-compatible implementation already does this.

An override receives the full `FunctionDeclaration`, so it can read annotations when preparing the schema, and returns an `array<string, mixed>|null`. It should leave the original declaration unchanged. For example, a provider whose API rejects a schema keyword can remove it from the returned array:

```php
/**
 * {@inheritDoc}
 */
protected function prepareFunctionParametersForRequest(
    FunctionDeclaration $functionDeclaration
): ?array {
    $parameters = $functionDeclaration->getParameters();
    if ($parameters !== null) {
        unset($parameters['additionalProperties']);
    }
    return $parameters;
}
```

The OpenAI-compatible serializer omits `parameters` when the hook returns `null` and includes it for any array, including `[]`. Providers still choose API fields and handle JSON encoding, including any required empty-object representation. Annotations remain available to providers but must not be sent as a generic field to APIs that do not accept them.

Applications must still validate tool arguments against the original schema, since preparation may remove constraints. The hook only prepares tool input schemas; it does not change function names or descriptions, or prepare structured output schemas.

### Automatic function call resolution

`PromptBuilder` delegates tool execution to an internal `FunctionCallRunner`. Each request uses the same model and dispatches the usual generation events. Automatic resolution requires one candidate. Providers must put all parts of one response, including parallel calls and reasoning, in that candidate.

The final result contains total token usage across all requests. Its `functionCallResolution` additional data includes `rounds`, `stopReason`, `resolvedCalls`, and the full conversation in `messages`. Each request dispatches `BeforeGenerateResultEvent` and `AfterGenerateResultEvent`. There is no extra event for the final aggregate result. Explicitly selected models follow the existing model selection rules and are not checked for chat history support during generation.

The `stopReason` field uses these strings:

- `completed`: The model returned a response without tool calls.
- `unresolvedFunctionCalls`: The resolver could not handle every call in the round. No calls in that round were executed.
- `incompleteFunctionCalls`: A call had no name, or the response finish reason was not `toolCalls`.
- `maxIterations`: The tool round limit was reached. Calls in the last response were not executed.

For example, callers can check `$result->getAdditionalData()['functionCallResolution']['stopReason'] === 'maxIterations'`. These strings are part of the result metadata contract. The constants used inside the SDK are private.

The runner checks every call with `canResolve()` before executing any. This stops unsupported batches, but does not make execution atomic. A later tool or model request can fail after earlier tools have run.

Exceptions stop the loop and pass to the caller. Completed tools are not rolled back, and a failed tool may already have caused side effects. Retrying the original prompt can repeat those actions. Applications that need recovery must record tool outcomes and decide which actions are safe to retry. The SDK does not retry tools or return partial progress after an exception.

## Class diagrams

This section shows comprehensive class diagrams for the proposed architecture. For explanation on specific terms, see the [glossary](./GLOSSARY.md).

**Note:** The class diagrams are not meant to be entirely comprehensive in terms of which AI features and capabilities are or will be supported. For now, they simply use "text generation", "image generation", "text to speech", "speech generation", and "embedding generation" for illustrative purposes. Other features like "music generation" or "video generation" etc. would work similarly.

**Note:** The class diagrams are also not meant to be comprehensive in terms of any specific configuration keys or parameters which are or will be supported. For now, the relevant definitions don't include any specific parameter names or constants.

### Overview: Fluent API for AI implementers

This is a subset of the overall class diagram, purely focused on the fluent API for AI implementers.

```mermaid
---
config:
  class:
    hideEmptyMembersBox: true
---
classDiagram
direction LR
    namespace AiClientNamespace {
        class AiClient {
            +prompt(string|Message|null $text = null) PromptBuilder$
            +input($input = null) EmbeddingBuilder$
            +message($input = null) MessageBuilder$
        }
    }

    namespace AiClientNamespace.Builders {
        class PromptBuilder {
            +withText(string $text) self
            +withFile($file, ?string $mimeType) self
            +withFunctionResponse(FunctionResponse $functionResponse) self
            +withMessageParts(...MessagePart $parts) self
            +withHistory(...Message $messages) self
            +withMessages(...Message $messages) self
            +usingModel(ModelInterface $model) self
            +usingModelPreference(...$preferredModels) self
            +usingModelConfig(ModelConfig $config) self
            +usingProvider(string $providerIdOrClassName) self
            +usingRequestOptions(RequestOptions $requestOptions) self
            +usingSystemInstruction(string $systemInstruction) self
            +usingMaxTokens(int $maxTokens) self
            +usingTemperature(float $temperature) self
            +usingTopP(float $topP) self
            +usingTopK(int $topK) self
            +usingStopSequences(...string $stopSequences) self
            +usingCandidateCount(int $candidateCount) self
            +usingFunctionDeclarations(...FunctionDeclaration $functionDeclarations) self
            +usingFunctionCallResolver(FunctionCallResolverInterface $functionCallResolver) self
            +usingMaxFunctionCallIterations(int $maxIterations) self
            +usingPresencePenalty(float $presencePenalty) self
            +usingFrequencyPenalty(float $frequencyPenalty) self
            +usingWebSearch(WebSearch $webSearch) self
            +usingTopLogprobs(?int $topLogprobs) self
            +asOutputMimeType(string $mimeType) self
            +asOutputSchema(array< string, mixed > $schema) self
            +asOutputModalities(...ModalityEnum $modalities) self
            +asOutputFileType(FileTypeEnum $fileType) self
            +asJsonResponse(?array< string, mixed > $schema) self
            +generateResult(?CapabilityEnum $capability) GenerativeAiResult
            +generateTextResult() GenerativeAiResult
            +generateImageResult() GenerativeAiResult
            +generateSpeechResult() GenerativeAiResult
            +convertTextToSpeechResult() GenerativeAiResult
            +generateVideoResult() GenerativeAiResult
            +generateText() string
            +generateTexts(?int $candidateCount) string[]
            +generateImage() File
            +generateImages(?int $candidateCount) File[]
            +convertTextToSpeech() File
            +convertTextToSpeeches(?int $candidateCount) File[]
            +generateSpeech() File
            +generateSpeeches(?int $candidateCount) File[]
            +generateVideo() File
            +generateVideos(?int $candidateCount) File[]
            +isSupported(?CapabilityEnum $capability) bool
            +isSupportedForTextGeneration() bool
            +isSupportedForImageGeneration() bool
            +isSupportedForTextToSpeechConversion() bool
            +isSupportedForVideoGeneration() bool
            +isSupportedForSpeechGeneration() bool
            +isSupportedForMusicGeneration() bool
            +isSupportedForEmbeddingGeneration() bool
        }

        class EmbeddingBuilder {
            +withInput(...$input) self
            +usingModel(ModelInterface $model) self
            +usingProviderModel(string $providerIdOrClassName, string $modelId) self
            +usingModelConfig(ModelConfig $config) self
            +usingRequestOptions(RequestOptions $requestOptions) self
            +usingDimensions(int $dimensions) self
            +isSupported() bool
            +generateEmbeddingResult() EmbeddingResult
            +generateEmbedding() Embedding
            +generateEmbeddings() Embedding[]
        }

        class MessageBuilder {
            +usingRole(MessageRoleEnum $role) self
            +usingUserRole() self
            +usingModelRole() self
            +withText(string $text) self
            +withFile($file, ?string $mimeType) self
            +withFunctionCall(FunctionCall $functionCall) self
            +withFunctionResponse(FunctionResponse $functionResponse) self
            +withMessageParts(...MessagePart $parts) self
            +get() Message
        }
    }

    AiClient .. PromptBuilder : creates
    AiClient .. EmbeddingBuilder : creates
    AiClient .. MessageBuilder : creates
```

### Overview: Traditional method call API for AI implementers

This is a subset of the overall class diagram, purely focused on the traditional method call API for AI implementers.

```mermaid
---
config:
  class:
    hideEmptyMembersBox: true
---
classDiagram
direction LR
    namespace AiClientNamespace {
        class AiClient {
            +generateResult(string|MessagePart|MessagePart[]|Message|Message[] $prompt, ModelInterface $model) GenerativeAiResult$
            +generateOperation(string|MessagePart|MessagePart[]|Message|Message[] $prompt, ModelInterface $model) GenerativeAiOperation$
            +generateTextResult(string|MessagePart|MessagePart[]|Message|Message[] $prompt, ModelInterface $model) GenerativeAiResult$
            +streamGenerateTextResult(string|MessagePart|MessagePart[]|Message|Message[] $prompt, ModelInterface $model) Generator< GenerativeAiResult >$
            +generateImageResult(string|MessagePart|MessagePart[]|Message|Message[] $prompt, ModelInterface $model) GenerativeAiResult$
            +convertTextToSpeechResult(string|MessagePart|MessagePart[]|Message|Message[] $prompt, ModelInterface $model) GenerativeAiResult$
            +generateSpeechResult(string|MessagePart|MessagePart[]|Message|Message[] $prompt, ModelInterface $model) GenerativeAiResult$
            +generateVideoResult(string|MessagePart|MessagePart[]|Message|Message[] $prompt, ModelInterface $model) GenerativeAiResult$
            +generateEmbeddingResult(string|MessagePart|File $input, ModelInterface|array $model, ModelConfig $modelConfig) EmbeddingResult$
            +generateEmbedding(string|MessagePart|File $input, ModelInterface|array $model, ModelConfig $modelConfig) Embedding$
            +generateEmbeddings(string[]|MessagePart[] $inputs, ModelInterface|array $model, ModelConfig $modelConfig) Embedding[]$
            +generateTextOperation(string|MessagePart|MessagePart[]|Message|Message[] $prompt, ModelInterface $model) GenerativeAiOperation$
            +generateImageOperation(string|MessagePart|MessagePart[]|Message|Message[] $prompt, ModelInterface $model) GenerativeAiOperation$
            +convertTextToSpeechOperation(string|MessagePart|MessagePart[]|Message|Message[] $prompt, ModelInterface $model) GenerativeAiOperation$
            +generateSpeechOperation(string|MessagePart|MessagePart[]|Message|Message[] $prompt, ModelInterface $model) GenerativeAiOperation$
            +generateVideoOperation(string|MessagePart|MessagePart[]|Message|Message[] $prompt, ModelInterface $model) GenerativeAiOperation$
            +generateEmbeddingOperation(string[]|MessagePart[] $inputs, ModelInterface $model) EmbeddingOperation$
        }
    }
```

### Overview: API for AI extenders

This is a subset of the overall class diagram, purely focused on the API for AI extenders.

```mermaid
---
config:
  class:
    hideEmptyMembersBox: true
---
classDiagram
direction LR
    namespace AiClientNamespace {
        class AiClient {
            +defaultRegistry() ProviderRegistry$
            +isConfigured(ProviderAvailabilityInterface $availability) bool$
        }
    }
    namespace AiClientNamespace.Providers {
        class ProviderRegistry {
            +registerProvider(string $className) void
            +getRegisteredProviderIds() string[]
            +hasProvider(string $idOrClassName) bool
            +getProviderClassName(string $id) string
            +isProviderConfigured(string $idOrClassName) bool
            +getProviderModel(string $idOrClassName, string $modelId, ModelConfig|array< string, mixed > $modelConfig) Model
            +findProviderModelsMetadataForSupport(string $idOrClassName, ModelRequirements $modelRequirements) ModelMetadata[]
            +findModelsMetadataForSupport(ModelRequirements $modelRequirements) ProviderModelMetadata[]
        }
    }

    AiClient "1" o-- "1..*" ProviderRegistry
```

### Details: Class diagram for AI implementers

```mermaid
---
config:
  class:
    hideEmptyMembersBox: true
---
classDiagram
direction LR
    namespace AiClientNamespace {
        class AiClient {
            +prompt(string|Message|null $text = null) PromptBuilder$
            +input($input = null) EmbeddingBuilder$
            +message($input = null) MessageBuilder$
            +defaultRegistry() ProviderRegistry$
            +isConfigured(ProviderAvailabilityInterface $availability) bool$
            +generateResult(string|MessagePart|MessagePart[]|Message|Message[] $prompt, ModelInterface $model) GenerativeAiResult$
            +generateOperation(string|MessagePart|MessagePart[]|Message|Message[] $prompt, ModelInterface $model) GenerativeAiOperation$
            +generateTextResult(string|MessagePart|MessagePart[]|Message|Message[] $prompt, ModelInterface $model) GenerativeAiResult$
            +streamGenerateTextResult(string|MessagePart|MessagePart[]|Message|Message[] $prompt, ModelInterface $model) Generator< GenerativeAiResult >$
            +generateImageResult(string|MessagePart|MessagePart[]|Message|Message[] $prompt, ModelInterface $model) GenerativeAiResult$
            +convertTextToSpeechResult(string|MessagePart|MessagePart[]|Message|Message[] $prompt, ModelInterface $model) GenerativeAiResult$
            +generateSpeechResult(string|MessagePart|MessagePart[]|Message|Message[] $prompt, ModelInterface $model) GenerativeAiResult$
            +generateVideoResult(string|MessagePart|MessagePart[]|Message|Message[] $prompt, ModelInterface $model) GenerativeAiResult$
            +generateEmbeddingResult(string|MessagePart|File $input, ModelInterface|array $model, ModelConfig $modelConfig) EmbeddingResult$
            +generateEmbedding(string|MessagePart|File $input, ModelInterface|array $model, ModelConfig $modelConfig) Embedding$
            +generateEmbeddings(string[]|MessagePart[] $inputs, ModelInterface|array $model, ModelConfig $modelConfig) Embedding[]$
            +generateTextOperation(string|MessagePart|MessagePart[]|Message|Message[] $prompt, ModelInterface $model) GenerativeAiOperation$
            +generateImageOperation(string|MessagePart|MessagePart[]|Message|Message[] $prompt, ModelInterface $model) GenerativeAiOperation$
            +convertTextToSpeechOperation(string|MessagePart|MessagePart[]|Message|Message[] $prompt, ModelInterface $model) GenerativeAiOperation$
            +generateSpeechOperation(string|MessagePart|MessagePart[]|Message|Message[] $prompt, ModelInterface $model) GenerativeAiOperation$
            +generateVideoOperation(string|MessagePart|MessagePart[]|Message|Message[] $prompt, ModelInterface $model) GenerativeAiOperation$
            +generateEmbeddingOperation(string[]|MessagePart[] $inputs, ModelInterface $model) EmbeddingOperation$
        }
    }

    namespace AiClientNamespace.Builders {
        class PromptBuilder {
            +withText(string $text) self
            +withFile($file, ?string $mimeType) self
            +withFunctionResponse(FunctionResponse $functionResponse) self
            +withMessageParts(...MessagePart $parts) self
            +withHistory(...Message $messages) self
            +withMessages(...Message $messages) self
            +usingModel(ModelInterface $model) self
            +usingModelConfig(ModelConfig $config) self
            +usingProvider(string $providerIdOrClassName) self
            +usingSystemInstruction(string $systemInstruction) self
            +usingMaxTokens(int $maxTokens) self
            +usingTemperature(float $temperature) self
            +usingTopP(float $topP) self
            +usingTopK(int $topK) self
            +usingStopSequences(...string $stopSequences) self
            +usingCandidateCount(int $candidateCount) self
            +usingFunctionDeclarations(...FunctionDeclaration $functionDeclarations) self
            +usingFunctionCallResolver(FunctionCallResolverInterface $functionCallResolver) self
            +usingMaxFunctionCallIterations(int $maxIterations) self
            +usingPresencePenalty(float $presencePenalty) self
            +usingFrequencyPenalty(float $frequencyPenalty) self
            +usingWebSearch(WebSearch $webSearch) self
            +usingTopLogprobs(?int $topLogprobs) self
            +asOutputMimeType(string $mimeType) self
            +asOutputSchema(array< string, mixed > $schema) self
            +asOutputModalities(...ModalityEnum $modalities) self
            +asOutputFileType(FileTypeEnum $fileType) self
            +asJsonResponse(?array< string, mixed > $schema) self
            +generateResult(?CapabilityEnum $capability) GenerativeAiResult
            +generateTextResult() GenerativeAiResult
            +generateImageResult() GenerativeAiResult
            +generateSpeechResult() GenerativeAiResult
            +convertTextToSpeechResult() GenerativeAiResult
            +generateVideoResult() GenerativeAiResult
            +generateText() string
            +generateTexts(?int $candidateCount) string[]
            +generateImage() File
            +generateImages(?int $candidateCount) File[]
            +convertTextToSpeech() File
            +convertTextToSpeeches(?int $candidateCount) File[]
            +generateSpeech() File
            +generateSpeeches(?int $candidateCount) File[]
            +generateVideo() File
            +generateVideos(?int $candidateCount) File[]
            +isSupportedForTextGeneration() bool
            +isSupportedForImageGeneration() bool
            +isSupportedForTextToSpeechConversion() bool
            +isSupportedForVideoGeneration() bool
            +isSupportedForSpeechGeneration() bool
            +isSupportedForMusicGeneration() bool
            +isSupportedForEmbeddingGeneration() bool
        }

        class EmbeddingBuilder {
            +withInput(...$input) self
            +usingModel(ModelInterface $model) self
            +usingProviderModel(string $providerIdOrClassName, string $modelId) self
            +usingModelConfig(ModelConfig $config) self
            +usingRequestOptions(RequestOptions $requestOptions) self
            +usingDimensions(int $dimensions) self
            +isSupported() bool
            +generateEmbeddingResult() EmbeddingResult
            +generateEmbedding() Embedding
            +generateEmbeddings() Embedding[]
        }

        class MessageBuilder {
            +usingRole(MessageRoleEnum $role) self
            +usingUserRole() self
            +usingModelRole() self
            +withText(string $text) self
            +withFile($file, ?string $mimeType) self
            +withFunctionCall(FunctionCall $functionCall) self
            +withFunctionResponse(FunctionResponse $functionResponse) self
            +withMessageParts(...MessagePart $parts) self
            +get() Message
        }
    }

    namespace AiClientNamespace.Files.DTO {
        class File {
            +fromUrl(string $url, ?string $mimeType) File$
            +fromDataUri(string $dataUri, ?string $mimeType) File$
            +fromBase64(string $base64, string $mimeType) File$
            +fromLocalPath(string $path, ?string $mimeType) File$
            +getFileType() FileTypeEnum
            +getMimeType() string
            +getUrl() ?string
            +getBase64Data() ?string
            +getJsonSchema() array< string, mixed >$
        }
    }

    namespace AiClientNamespace.Files.Enums {
        class FileTypeEnum {
            INLINE
            REMOTE
        }
    }

    namespace AiClientNamespace.Messages.DTO {
        class Message {
            +getRole() MessageRoleEnum
            +getParts() MessagePart[]
            +getJsonSchema() array< string, mixed >$
        }
        class MessagePart {
            +getType() MessagePartTypeEnum
            +getText() string?
            +getFile() File?
            +getFunctionCall() FunctionCall?
            +getFunctionResponse() FunctionResponse?
            +getJsonSchema() array< string, mixed >$
        }
        class ModelMessage {
        }
        class UserMessage {
        }
    }

    namespace AiClientNamespace.Messages.Enums {
        class MessagePartTypeEnum {
            TEXT
            FILE
            FUNCTION_CALL
            FUNCTION_RESPONSE
        }
        class MessageRoleEnum {
            USER
            MODEL
        }
        class ModalityEnum {
            TEXT
            DOCUMENT
            IMAGE
            AUDIO
            VIDEO
        }
    }

    namespace AiClientNamespace.Operations.Contracts {
        class OperationInterface {
            +getId() string
            +getState() OperationStateEnum
            +getJsonSchema() array< string, mixed >$
        }
    }

    namespace AiClientNamespace.Operations.Enums {
        class OperationStateEnum {
            STARTING
            PROCESSING
            SUCCEEDED
            FAILED
            CANCELED
        }
    }

    namespace AiClientNamespace.Operations.DTO {
        class EmbeddingOperation {
            +getId() string
            +getState() OperationStateEnum
            +getResult() EmbeddingResult
            +getJsonSchema() array< string, mixed >$
        }
        class GenerativeAiOperation {
            +getId() string
            +getState() OperationStateEnum
            +getResult() GenerativeAiResult
            +getJsonSchema() array< string, mixed >$
        }
    }

    namespace AiClientNamespace.Results.Contracts {
        class ResultInterface {
            +getId() string
            +getTokenUsage() TokenUsage
            +getProviderMetadata() array< string, mixed >
            +getJsonSchema() array< string, mixed >$
        }
    }

    namespace AiClientNamespace.Results.DTO {
        class Candidate {
            +getMessage() Message
            +getFinishReason() FinishReasonEnum
            +getTokenCount() int
            +getJsonSchema() array< string, mixed >$
        }
        class Embedding {
            +getValues() float[]
            +getDimensions() int
            +count() int
            +getJsonSchema() array< string, mixed >$
        }
        class EmbeddingResult {
            +getId() string
            +getEmbeddings() Embedding[]
            +getEmbedding() Embedding
            +getDimensions() int
            +getTokenUsage() TokenUsage
            +getProviderMetadata() array< string, mixed >
            +getJsonSchema() array< string, mixed >$
        }
        class GenerativeAiResult {
            +getId() string
            +getCandidates() Candidate[]
            +getTokenUsage() TokenUsage
            +getProviderMetadata() array< string, mixed >
            +getJsonSchema() array< string, mixed >$
            %% The following utility methods transform the result candidates into a specific shape.
            +toText() string
            +toImageFile() File
            +toAudioFile() File
            +toVideoFile() File
            +toMessage() Message
            +toTexts() string[]
            +toImageFiles() File[]
            +toAudioFiles() File[]
            +toVideoFiles() File[]
            +toMessages() Message[]
        }
        class TokenUsage {
            +getPromptTokens() int
            +getCompletionTokens() int
            +getTotalTokens() int
            +getJsonSchema() array< string, mixed >$
        }
    }

    namespace AiClientNamespace.Results.Enums {
        class FinishReasonEnum {
            STOP
            LENGTH
            CONTENT_FILTER
            TOOL_CALLS
            ERROR
        }
    }

    namespace AiClientNamespace.Tools.DTO {
        class FunctionCall {
            +getId() ?string
            +getName() ?string
            +getArgs() array< string, mixed >
            +getJsonSchema() array< string, mixed >$
        }
        class FunctionDeclaration {
            +getName() string
            +getDescription() string
            +getParameters() mixed
            +getAnnotations() array< string, mixed >
            +getJsonSchema() array< string, mixed >$
        }
        class FunctionResponse {
            +getId() ?string
            +getName() ?string
            +getResponse() mixed
            +getJsonSchema() array< string, mixed >$
        }
        class Tool {
            +getType() ToolType
            +getFunctionDeclarations() FunctionDeclaration[]?
            +getWebSearch() WebSearch?
            +getJsonSchema() array< string, mixed >$
        }
        class WebSearch {
            +getAllowedDomains() string[]
            +getDisallowedDomains() string[]
            +getJsonSchema() array< string, mixed >$
        }
    }

    namespace AiClientNamespace.Util {
        class CandidatesUtil {
            +toTexts(Candidate[] $candidates) string[]$
            +toImageFiles(Candidate[] $candidates) File[]$
            +toAudioFiles(Candidate[] $candidates) File[]$
            +toVideoFiles(Candidate[] $candidates) File[]$
            +toFirstText(Candidate[] $candidates) string$
            +toFirstImageFile(Candidate[] $candidates) File$
            +toFirstAudioFile(Candidate[] $candidates) File$
            +toFirstVideoFile(Candidate[] $candidates) File$
        }
        class MessageUtil {
            +toText(Message $message) string$
            +toImageFile(Message $message) File$
            +toAudioFile(Message $message) File$
            +toVideoFile(Message $message) File$
        }
        class RequirementsUtil {
            +inferRequirements(Message[] $messages, ModelConfig $modelConfig) ModelRequirements$
        }
    }

    <<interface>> OperationInterface
    <<interface>> ResultInterface
    <<Enumeration>> MessageRoleEnum
    <<Enumeration>> MessagePartTypeEnum
    <<Enumeration>> FinishReasonEnum
    <<Enumeration>> OperationStateEnum
    <<Enumeration>> ModalityEnum

    AiClient .. Message : receives
    AiClient .. MessagePart : receives
    AiClient .. PromptBuilder : creates
    AiClient .. EmbeddingBuilder : creates
    AiClient .. MessageBuilder : creates
    AiClient .. GenerativeAiResult : creates
    AiClient .. EmbeddingResult : creates
    AiClient .. GenerativeAiOperation : creates
    AiClient .. EmbeddingOperation : creates
    PromptBuilder .. GenerativeAiResult : creates
    PromptBuilder .. GenerativeAiOperation : creates
    EmbeddingBuilder .. EmbeddingResult : creates
    EmbeddingBuilder .. EmbeddingOperation : creates
    MessageBuilder .. Message : creates
    Message "1" *-- "1..*" MessagePart
    MessagePart "1" o-- "0..1" File
    MessagePart "1" o-- "0..1" FunctionCall
    MessagePart "1" o-- "0..1" FunctionResponse
    GenerativeAiOperation "1" o-- "0..1" GenerativeAiResult
    EmbeddingOperation "1" o-- "0..1" EmbeddingResult
    GenerativeAiResult "1" o-- "1..*" Candidate
    GenerativeAiResult "1" o-- "1" TokenUsage
    EmbeddingResult "1" o-- "1..*" Embedding
    EmbeddingResult "1" o-- "1" TokenUsage
    Candidate "1" o-- "1" Message
    Message ..> MessageRoleEnum
    MessagePart ..> MessagePartTypeEnum
    OperationInterface ..> OperationStateEnum
    GenerativeAiOperation ..> OperationStateEnum
    Candidate ..> FinishReasonEnum
    Message <|-- UserMessage
    Message <|-- ModelMessage
    OperationInterface <|-- GenerativeAiOperation
    OperationInterface <|-- EmbeddingOperation
    ResultInterface <|-- GenerativeAiResult
    ResultInterface <|-- EmbeddingResult
    Tool "1" o-- "0..*" FunctionDeclaration
    Tool "1" o-- "0..1" WebSearch
```

## HTTP Communication Layer

This section describes the HTTP communication architecture that differs from the original design. Instead of models directly using PSR-18 HTTP clients, we introduce a layer of abstraction that provides better separation of concerns and flexibility.

### Design Principles

1. **Custom Request/Response Objects**: Models create and receive custom Request and Response objects specific to this library
2. **HttpTransporter**: A dedicated class that handles the translation between custom objects and PSR standards
3. **HTTPlug Integration**: Uses HTTPlug's Discovery component for automatic detection of available HTTP clients and factories
4. **PSR Compliance**: The transporter uses PSR-7 (HTTP messages), PSR-17 (HTTP factories), and PSR-18 (HTTP client) internally
5. **No Direct Coupling**: The library remains decoupled from any specific HTTP client implementation
6. **Provider Domain Location**: HTTP components are located within the Providers domain (`src/Providers/Http/`) as they are provider-specific infrastructure
7. **Per-request Transport Options**: Request-specific transport settings flow through a `RequestOptions` DTO, allowing callers to control timeouts and redirect handling on a per-request basis
8. **Extensible Client Support**: HTTP clients can opt into receiving request options by implementing `ClientWithOptionsInterface`, and the transporter automatically bridges well-known client shapes such as Guzzle's `send($request, array $options)` signature
9. **Synchronous Only**: Currently supports only synchronous HTTP requests. Async support may be added in the future if needed

### HTTP Communication Flow

```mermaid
sequenceDiagram
    participant Model
    participant HttpTransporter
    participant RequestOptions
    participant PSR17Factory
    participant Client

    Model->>HttpTransporter: send(Request, ?RequestOptions)
    HttpTransporter-->>RequestOptions: buildOptions(Request)
    HttpTransporter->>PSR17Factory: createRequest(Request)
    PSR17Factory-->>HttpTransporter: PSR-7 Request
    alt Client implements ClientWithOptionsInterface
        HttpTransporter->>Client: sendRequestWithOptions(PSR-7 Request, RequestOptions)
    else Client has Guzzle send signature
        HttpTransporter->>Client: send(PSR-7 Request, guzzleOptions)
    else Plain PSR-18 client
        HttpTransporter->>Client: sendRequest(PSR-7 Request)
    end
    Client-->>HttpTransporter: PSR-7 Response
    HttpTransporter->>PSR17Factory: parseResponse(PSR-7 Response)
    PSR17Factory-->>HttpTransporter: Response
    HttpTransporter-->>Model: Response
```

Whenever request options are present, the transporter enriches the PSR-18 call path: it translates the `RequestOptions` DTO into the client’s native format. Clients that implement `ClientWithOptionsInterface` receive the DTO directly, while Guzzle-style clients are detected through reflection and receive an options array (e.g., `timeout`, `connect_timeout`, `allow_redirects`).

### ClientWithOptionsInterface

`ClientWithOptionsInterface` is a lightweight extension point for HTTP clients that already support per-request configuration. By implementing it, a client (for example, a wrapper around Guzzle or the WordPress AI Client’s richer transporter) can accept a `RequestOptions` instance directly through `sendRequestWithOptions()`. The transporter prefers this pathway, falling back to Guzzle detection or plain PSR-18 `sendRequest()` when the interface is not implemented, keeping the core agnostic while still allowing rich integrations.

### Details: Class diagram for AI extenders

```mermaid
---
config:
  class:
    hideEmptyMembersBox: true
---
classDiagram
direction LR
    namespace AiClientNamespace.Providers {
        class ProviderRegistry {
            +registerProvider(string $className) void
            +hasProvider(string $idOrClassName) bool
            +getProviderClassName(string $id) string
            +isProviderConfigured(string $idOrClassName) bool
            +getProviderModel(string $idOrClassName, string $modelId, ModelConfig|array< string, mixed > $modelConfig) ModelInterface
            +findProviderModelsMetadataForSupport(string $idOrClassName, ModelRequirements $modelRequirements) ModelMetadata[]
            +findModelsMetadataForSupport(ModelRequirements $modelRequirements) AiProviderModelMetadata[]
        }
    }

    namespace AiClientNamespace.Providers.Contracts {
        class ModelMetadataDirectoryInterface {
            +listModelMetadata() ModelMetadata[]
            +hasModelMetadata(string $modelId) bool
            +getModelMetadata(string $modelId) ModelMetadata
        }
        class ProviderAvailabilityInterface {
            +isConfigured() bool
        }
        class ProviderInterface {
            +metadata() ProviderMetadata$
            +model(string $modelId, ModelConfig|array< string, mixed > $modelConfig) ModelInterface$
            +availability() ProviderAvailabilityInterface$
            +modelMetadataDirectory() ModelMetadataDirectoryInterface$
        }
        class ProviderOperationsHandlerInterface {
            +getOperation(string $operationId) OperationInterface
        }
        class ProviderWithOperationsHandlerInterface {
            +operationsHandler() ProviderOperationsHandlerInterface$
        }
    }

    namespace AiClientNamespace.Providers.DTO {
        class ProviderMetadata {
            +getId() string
            +getName() string
            +getType() ProviderTypeEnum
            +getJsonSchema() array< string, mixed >$
        }
        class ProviderModelsMetadata {
            +getProvider() ProviderMetadata
            +getModels() ModelMetadata[]
            +getJsonSchema() array< string, mixed >$
        }
    }

    namespace AiClientNamespace.Providers.Enums {
        class ProviderTypeEnum {
            CLOUD
            SERVER
            CLIENT
        }
        class ToolTypeEnum {
            FUNCTION_DECLARATIONS
            WEB_SEARCH
        }
    }

    namespace AiClientNamespace.Providers.Http.Contracts {
        class HttpTransporterInterface {
            +send(Request $request, ?RequestOptions $options) Response
        }
        class ClientWithOptionsInterface {
            +sendRequestWithOptions(RequestInterface $request, RequestOptions $options) ResponseInterface
        }
        class RequestAuthenticationInterface {
            +authenticateRequest(Request $request) Request
            +getJsonSchema() array< string, mixed >$
        }
        class WithHttpTransporterInterface {
            +setHttpTransporter(HttpTransporterInterface $transporter) void
            +getHttpTransporter() HttpTransporterInterface
        }
        class WithRequestAuthenticationInterface {
            +setRequestAuthentication(RequestAuthenticationInterface $authentication) void
            +getRequestAuthentication() RequestAuthenticationInterface
        }
    }

    namespace AiClientNamespace.Providers.Http.DTO {
        class Request {
            +getMethod() string
            +getUri() string
            +getHeaders() array< string, string[] >
            +getBody() ?string
            +getData() ?array< string, mixed >
            +getOptions() ?RequestOptions
            +withHeader(string $name, string|list< string > $value) self
            +withData(string|array< string, mixed > $data) self
            +withOptions(?RequestOptions $options) self
            +toArray() array< string, mixed >
            +getJsonSchema() array< string, mixed >$
            +fromArray(array< string, mixed > $array) self$
            +fromPsrRequest(RequestInterface $psrRequest) self$
        }
        class RequestOptions {
            +setTimeout(?float $timeout) void
            +setConnectTimeout(?float $timeout) void
            +setMaxRedirects(?int $maxRedirects) void
            +getTimeout() ?float
            +getConnectTimeout() ?float
            +allowsRedirects() ?bool
            +getMaxRedirects() ?int
            +toArray() array< string, mixed >
            +getJsonSchema() array< string, mixed >$
        }

        class Response {
            +getStatusCode() int
            +getHeaders() array< string, string[] >
            +getBody() ?string
            +getData() ?array< string, mixed >
            +getJsonSchema() array< string, mixed >$
        }
    }

    namespace AiClientNamespace.Providers.Models.Contracts {
        class ModelInterface {
            +metadata() ModelMetadata
            +setConfig(ModelConfig $config) void
            +getConfig() ModelConfig
        }
        class WithEmbeddingOperationsInterface {
            +getOperation(string $operationId) EmbeddingOperation
        }
    }

    namespace AiClientNamespace.Providers.Models.DTO {
        class ModelConfig {
            +setOutputModalities(ModalityEnum[] $modalities) void
            +getOutputModalities() ModalityEnum[]
            +setSystemInstruction(string $systemInstruction) void
            +getSystemInstruction() string?
            +setCandidateCount(int $candidateCount) void
            +getCandidateCount() int
            +setMaxTokens(int $maxTokens) void
            +getMaxTokens() int
            +setTemperature(float $temperature) void
            +getTemperature() float
            +setTopK(int $topK) void
            +getTopK() int
            +setTopP(float $topP) void
            +getTopP() float
            +setOutputMimeType(string $outputMimeType) void
            +getOutputMimeType() string
            +setOutputSchema(array< string, mixed > $outputSchema) void
            +getOutputSchema() array< string, mixed >
            +setCustomOption(string $key, mixed $value) void
            +getCustomOption(string $key) mixed
            +getCustomOptions() array< string, mixed >
            +setTools(Tool[] $tools) void
            +getTools() Tool[]
            +getJsonSchema() array< string, mixed >$
        }
        class ModelMetadata {
            +getId() string
            +getName() string
            +getSupportedCapabilities() CapabilityEnum[]
            +getSupportedOptions() SupportedOption[]
            +getJsonSchema() array< string, mixed >$
        }
        class ModelRequirements {
            getRequiredCapabilities() CapabilityEnum[]
            getRequiredOptions() RequiredOption[]
        }
        class RequiredOption {
            +getName() string
            +getValue() mixed
            +getJsonSchema() array< string, mixed >$
        }
        class SupportedOption {
            +getName() string
            +isSupportedValue(mixed $value) bool
            +getSupportedValues() mixed[]
            +getJsonSchema() array< string, mixed >$
        }
    }

    namespace AiClientNamespace.Providers.Models.Enums {
        class CapabilityEnum {
            TEXT_GENERATION
            IMAGE_GENERATION
            TEXT_TO_SPEECH_CONVERSION
            SPEECH_GENERATION
            MUSIC_GENERATION
            VIDEO_GENERATION
            EMBEDDING_GENERATION
            CHAT_HISTORY
        }
        class OptionEnum {
            INPUT_MODALITIES
            OUTPUT_MODALITIES
            SYSTEM_INSTRUCTION
            CANDIDATE_COUNT
            MAX_TOKENS
            TEMPERATURE
            TOP_K
            TOP_P
            OUTPUT_MIME_TYPE
            OUTPUT_SCHEMA
        }
    }

    namespace AiClientNamespace.Providers.Models.EmbeddingGeneration.Contracts {
        class EmbeddingGenerationModelInterface {
            +generateEmbeddingResult(MessagePart[] $inputs) EmbeddingResult
        }
        class EmbeddingGenerationOperationModelInterface {
            +generateEmbeddingOperation(MessagePart[] $inputs) EmbeddingOperation
        }
    }

    namespace AiClientNamespace.Providers.Models.ImageGeneration.Contracts {
        class ImageGenerationModelInterface {
            +generateImageResult(Message[] $prompt) GenerativeAiResult
        }
        class ImageGenerationOperationModelInterface {
            +generateImageOperation(Message[] $prompt) GenerativeAiOperation
        }
    }

    namespace AiClientNamespace.Providers.Models.SpeechGeneration.Contracts {
        class SpeechGenerationModelInterface {
            +generateSpeechResult(Message[] $prompt) GenerativeAiResult
        }
        class SpeechGenerationOperationModelInterface {
            +generateSpeechOperation(Message[] $prompt) GenerativeAiOperation
        }
    }

    namespace AiClientNamespace.Providers.Models.VideoGeneration.Contracts {
        class VideoGenerationModelInterface {
            +generateVideoResult(Message[] $prompt) GenerativeAiResult
        }
        class VideoGenerationOperationModelInterface {
            +generateVideoOperation(Message[] $prompt) GenerativeAiOperation
        }
    }

    namespace AiClientNamespace.Providers.Models.TextGeneration.Contracts {
        class TextGenerationModelInterface {
            +generateTextResult(Message[] $prompt) GenerativeAiResult
            +streamGenerateTextResult(Message[] $prompt) Generator< GenerativeAiResult >
        }
        class TextGenerationOperationModelInterface {
            +generateTextOperation(Message[] $prompt) GenerativeAiOperation
        }
    }

    namespace AiClientNamespace.Providers.Models.TextToSpeechConversion.Contracts {
        class TextToSpeechConversionModelInterface {
            +convertTextToSpeechResult(Message[] $prompt) GenerativeAiResult
        }
        class TextToSpeechConversionOperationModelInterface {
            +convertTextToSpeechOperation(Message[] $prompt) GenerativeAiOperation
        }
    }

    namespace AiClientNamespace.Providers.Models.Util {
        class CapabilitiesUtil {
            +getSupportedCapabilities(ModelInterface|string $modelClass) CapabilityEnum[]$
            +getSupportedOptions(ModelInterface|string $modelClass) SupportedOption[]$
        }
    }

    namespace AiClientNamespace.Tools.DTO {
        class FunctionDeclaration {
            +getName() string
            +getDescription() string
            +getParameters() mixed
            +getAnnotations() array< string, mixed >
            +getJsonSchema() array< string, mixed >$
        }
        class Tool {
            +getType() ToolType
            +getFunctionDeclarations() FunctionDeclaration[]?
            +getWebSearch() WebSearch?
            +getJsonSchema() array< string, mixed >$
        }
        class WebSearch {
            +getAllowedDomains() string[]
            +getDisallowedDomains() string[]
            +getJsonSchema() array< string, mixed >$
        }
    }

    <<interface>> ProviderInterface
    <<interface>> ModelInterface
    <<interface>> ProviderAvailabilityInterface
    <<interface>> ModelMetadataDirectoryInterface
    <<interface>> ProviderOperationsHandlerInterface
    <<interface>> ProviderWithOperationsHandlerInterface
    <<interface>> WithEmbeddingOperationsInterface
    <<interface>> TextGenerationModelInterface
    <<interface>> ImageGenerationModelInterface
    <<interface>> TextToSpeechConversionModelInterface
    <<interface>> SpeechGenerationModelInterface
    <<interface>> EmbeddingGenerationModelInterface
    <<interface>> TextGenerationOperationModelInterface
    <<interface>> ImageGenerationOperationModelInterface
    <<interface>> TextToSpeechConversionOperationModelInterface
    <<interface>> SpeechGenerationOperationModelInterface
    <<interface>> EmbeddingGenerationOperationModelInterface
    <<interface>> HttpTransporterInterface
    <<interface>> ClientWithOptionsInterface
    <<interface>> WithHttpTransporterInterface
    <<interface>> RequestAuthenticationInterface
    <<interface>> WithRequestAuthenticationInterface
    <<Enumeration>> CapabilityEnum
    <<Enumeration>> OptionEnum
    <<Enumeration>> ProviderTypeEnum

    ProviderInterface .. ModelInterface : creates
    ProviderInterface "1" *-- "1" ProviderMetadata
    ProviderInterface "1" *-- "1" ProviderAvailabilityInterface
    ProviderInterface "1" *-- "1" ModelMetadataDirectoryInterface
    ProviderWithOperationsHandlerInterface "1" *-- "1" ProviderOperationsHandlerInterface
    ModelInterface "1" *-- "1" ModelMetadata
    ModelInterface "1" *-- "1" ModelConfig
    ProviderModelsMetadata "1" o-- "1" ProviderMetadata
    ProviderModelsMetadata "1" o-- "1..*" ModelMetadata
    ProviderRegistry "1" o-- "0..*" ProviderInterface
    ProviderRegistry "1" o-- "0..*" ProviderMetadata
    ModelMetadataDirectoryInterface "1" o-- "1..*" ModelMetadata
    ModelMetadata "1" o-- "1..*" CapabilityEnum
    ModelMetadata "1" o-- "0..*" SupportedOption
    ModelRequirements "1" o-- "1..*" CapabilityEnum
    ModelRequirements "1" o-- "0..*" RequiredOption
    ModelConfig "1" o-- "0..*" Tool
    Tool "1" o-- "0..*" FunctionDeclaration
    Tool "1" o-- "0..1" WebSearch
    ProviderMetadata ..> ProviderTypeEnum
    ModelMetadata ..> CapabilityEnum
    ModelMetadata ..> SupportedOption
    ModelInterface <|-- TextGenerationModelInterface
    ModelInterface <|-- ImageGenerationModelInterface
    ModelInterface <|-- TextToSpeechConversionModelInterface
    ModelInterface <|-- SpeechGenerationModelInterface
    ModelInterface <|-- EmbeddingGenerationModelInterface
    ModelInterface <|-- TextGenerationOperationModelInterface
    ModelInterface <|-- ImageGenerationOperationModelInterface
    ModelInterface <|-- TextToSpeechConversionOperationModelInterface
    ModelInterface <|-- SpeechGenerationOperationModelInterface
    ModelInterface <|-- EmbeddingGenerationOperationModelInterface
```
