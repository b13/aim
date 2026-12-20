<?php

declare(strict_types=1);

/*
 * This file is part of TYPO3 CMS-based extension "aim" by b13.
 *
 * It is free software; you can redistribute it and/or modify it under
 * the terms of the GNU General Public License, either version 2
 * of the License, or any later version.
 */

namespace B13\Aim\Provider\SymfonyAi;

use B13\Aim\Capability\ConversationCapableInterface;
use B13\Aim\Capability\EmbeddingCapableInterface;
use B13\Aim\Capability\ImageGenerationCapableInterface;
use B13\Aim\Capability\TextGenerationCapableInterface;
use B13\Aim\Capability\ToolCallingCapableInterface;
use B13\Aim\Capability\TranslationCapableInterface;
use B13\Aim\Capability\VisionCapableInterface;
use B13\Aim\Domain\Model\ProviderConfiguration;
use B13\Aim\Provider\AiProviderInterface;
use B13\Aim\Provider\CredentialRedactor;
use B13\Aim\Provider\SymfonyAi\Event\ModifySymfonyAiHttpClientEvent;
use B13\Aim\Request\ConversationRequest;
use B13\Aim\Request\EmbeddingRequest;
use B13\Aim\Request\ImageGenerationRequest;
use B13\Aim\Request\Message\AbstractMessage;
use B13\Aim\Request\Message\AssistantMessage;
use B13\Aim\Request\Message\ToolMessage;
use B13\Aim\Request\ProviderMetadata;
use B13\Aim\Request\TextGenerationRequest;
use B13\Aim\Request\ToolCallingRequest;
use B13\Aim\Request\ToolDefinition;
use B13\Aim\Request\ToolResult;
use B13\Aim\Request\TranslationRequest;
use B13\Aim\Request\VisionRequest;
use B13\Aim\Response\AiUsageStatistics;
use B13\Aim\Response\ConversationResponse;
use B13\Aim\Response\EmbeddingResponse;
use B13\Aim\Response\GeneratedImage;
use B13\Aim\Response\ImageGenerationResponse;
use B13\Aim\Response\StreamChunkIterator;
use B13\Aim\Response\TextResponse;
use B13\Aim\Response\ToolCall;
use B13\Aim\Response\ToolCallingResponse;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\AI\Platform\Exception\BadRequestException;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\ProviderInterface;
use Symfony\AI\Platform\Result\BinaryResult;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\ToolCall as SymfonyToolCall;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool as SymfonyTool;
use TYPO3\CMS\Core\Log\LogManager;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Bridges any Symfony AI Platform bridge to AiM's provider system.
 *
 * This adapter wraps a Symfony AI bridge (OpenAI, Anthropic, Gemini, Mistral,
 * etc.) as a native AiM provider. All requests flow through AiM's full
 * middleware pipeline: logging, cost tracking, capability validation, fallback.
 * The adapter only handles request/response mapping.
 *
 * Install a Symfony AI bridge package (e.g. symfony/ai-open-ai-platform),
 * then configure a provider in AiM's backend module. Available bridges are
 * auto-discovered at container compile time.
 */
class SymfonyAiPlatformAdapter implements
    AiProviderInterface,
    VisionCapableInterface,
    ConversationCapableInterface,
    TextGenerationCapableInterface,
    TranslationCapableInterface,
    ToolCallingCapableInterface,
    EmbeddingCapableInterface,
    ImageGenerationCapableInterface
{
    /**
     * Sampling options that only tune the output. A model that rejects one
     * still answers the request, so these are dropped and retried rather than
     * failing the request. Anything else a model rejects fails as usual.
     */
    private const SAMPLING_HINTS = ['temperature', 'top_p', 'top_k'];

    /** @var array<string, ProviderInterface> Providers cached by configuration key */
    private array $platforms = [];

    private readonly string $maxTokensKey;
    private readonly string $endpointParam;
    private readonly bool $factoryAcceptsEndpoint;
    private readonly bool $factoryAcceptsApiKey;
    private readonly bool $factoryAcceptsHttpClient;
    private readonly bool $acceptsProviderMetadata;

    /**
     * @param string $factoryClass Fully-qualified class name of the bridge's Factory
     * @param string $factoryParam Name of the factory parameter to pass the config value to ('apiKey' or 'endpoint')
     * @param CredentialRedactor $redactor The redactor is defaulted rather than injected, so the bridge
     *                                     definitions the compiler pass builds stay two-argument.
     */
    public function __construct(
        private readonly string $factoryClass,
        private readonly string $factoryParam = 'apiKey',
        private readonly CredentialRedactor $redactor = new CredentialRedactor(),
    ) {
        $this->maxTokensKey = self::resolveMaxTokensKey($factoryClass);
        $this->acceptsProviderMetadata = self::supportsProviderMetadata($factoryClass);
        $parameters = self::resolveFactoryParameterNames($factoryClass);
        $this->endpointParam = $parameters['endpoint'] ?? 'endpoint';
        $this->factoryAcceptsEndpoint = isset($parameters['endpoint']);
        $this->factoryAcceptsApiKey = isset($parameters['apiKey']);
        $this->factoryAcceptsHttpClient = isset($parameters['httpClient']);
    }

    /**
     * Which arguments Factory::createProvider() declares, and under which name
     * (endpoint, hostUrl or baseUrl).
     *
     * @return array{endpoint?: string, apiKey?: string, httpClient?: 'httpClient'}
     */
    private static function resolveFactoryParameterNames(string $factoryClass): array
    {
        $names = [];
        try {
            foreach ((new \ReflectionMethod($factoryClass, 'createProvider'))->getParameters() as $parameter) {
                $name = $parameter->getName();
                if (in_array($name, ['endpoint', 'hostUrl', 'baseUrl'], true)) {
                    $names['endpoint'] ??= $name;
                }
                if ($name === 'apiKey') {
                    $names['apiKey'] = $name;
                }
                if ($name === 'httpClient') {
                    $names['httpClient'] = $name;
                }
            }
        } catch (\ReflectionException) {
        }

        return $names;
    }

    /**
     * Every catch block goes through here: the configuration is still in scope,
     * so this is where a quoted credential can be redacted.
     */
    private function describeError(\Throwable $e, ProviderConfiguration $configuration): string
    {
        return 'Symfony AI error: ' . $this->redactor->redact($e->getMessage(), $configuration->apiKey);
    }

    public function processVisionRequest(VisionRequest $request): TextResponse
    {
        $messages = new MessageBag(
            Message::forSystem($request->systemPrompt ?: 'You are a helpful AI assistant that analyzes images.'),
            Message::ofUser(
                $request->prompt,
                Image::fromDataUrl('data:' . $request->mimeType . ';base64,' . $request->imageData),
            ),
        );

        try {
            $platform = $this->getPlatform($request->configuration);
            $options = $this->buildOptions($request->maxTokens, $request->temperature, $this->providerMetadataOptions($request->metadata));
            $result = $this->invoke($platform, $request->configuration->model, $messages, $options);
            return $this->toTextResponse($result, $request->configuration);
        } catch (\Throwable $e) {
            return new TextResponse('', errors: [$this->describeError($e, $request->configuration)]);
        }
    }

    public function processTextGenerationRequest(TextGenerationRequest $request): TextResponse
    {
        $messages = new MessageBag(
            Message::forSystem($request->systemPrompt ?: 'You are a helpful AI assistant.'),
            Message::ofUser($request->prompt),
        );

        $extra = [];
        if ($request->responseFormat !== null) {
            $extra['response_format'] = $request->responseFormat->toArray();
        }
        try {
            $options = $this->buildOptions(
                $request->maxTokens,
                $request->temperature,
                $extra + $this->providerMetadataOptions($request->metadata),
            );
            $platform = $this->getPlatform($request->configuration);
            $result = $this->invoke($platform, $request->configuration->model, $messages, $options);
            return $this->toTextResponse($result, $request->configuration);
        } catch (\Throwable $e) {
            return new TextResponse('', errors: [$this->describeError($e, $request->configuration)]);
        }
    }

    public function processTranslationRequest(TranslationRequest $request): TextResponse
    {
        $systemPrompt = $request->systemPrompt
            ?: 'You are an AI assistant that accurately translates text while preserving the original meaning, tone, and context. Adapt cultural references where appropriate and ensure the result sounds natural and fluent in the target language. Output ONLY the translated text. No explanations, no alternatives, no commentary.';
        $userPrompt = sprintf(
            "Translate the following text from %s to %s. Maintain the original tone, context, and meaning.\n\nText: \"%s\"",
            $request->sourceLanguage,
            $request->targetLanguage,
            $request->text,
        );
        $messages = new MessageBag(
            Message::forSystem($systemPrompt),
            Message::ofUser($userPrompt),
        );

        try {
            $platform = $this->getPlatform($request->configuration);
            $options = $this->buildOptions($request->maxTokens, $request->temperature, $this->providerMetadataOptions($request->metadata));
            $result = $this->invoke($platform, $request->configuration->model, $messages, $options);
            return $this->toTextResponse($result, $request->configuration);
        } catch (\Throwable $e) {
            return new TextResponse('', errors: [$this->describeError($e, $request->configuration)]);
        }
    }

    public function processConversationRequest(ConversationRequest $request): ConversationResponse
    {
        $stream = $request->stream ?? false;
        $messages = $this->buildMessageBag($request->messages, $request->systemPrompt);

        $extra = [];
        if ($request->responseFormat !== null) {
            $extra['response_format'] = $request->responseFormat->toArray();
        }
        if ($stream) {
            $extra['stream'] = true;
        }
        try {
            $options = $this->buildOptions(
                $request->maxTokens,
                $request->temperature,
                $extra + $this->providerMetadataOptions($request->metadata),
            );
            $platform = $this->getPlatform($request->configuration);
            $result = $this->invoke($platform, $request->configuration->model, $messages, $options);

            if ($stream) {
                $streamIterator = new StreamChunkIterator(
                    $result->asStream(),
                    $request->configuration,
                );
                return new ConversationResponse('', streamIterator: $streamIterator);
            }

            $textResponse = $this->toTextResponse($result, $request->configuration);
            return new ConversationResponse(
                $textResponse->content,
                $textResponse->usage,
                $textResponse->rawResponse,
                $textResponse->errors,
            );
        } catch (\Throwable $e) {
            return new ConversationResponse('', errors: [$this->describeError($e, $request->configuration)]);
        }
    }

    public function processToolCallingRequest(ToolCallingRequest $request): ToolCallingResponse
    {
        $messages = $this->buildMessageBag($request->messages, $request->systemPrompt, true, $request->toolResults);

        $tools = array_map(
            static fn($tool) => new SymfonyTool(
                new ExecutionReference($tool->name),
                $tool->name,
                $tool->description,
                $tool->parameters ?: ['type' => 'object'],
            ),
            $request->tools,
        );

        $extra = ['tools' => $tools];
        if ($request->stream) {
            $extra['stream'] = true;
        }
        try {
            $options = $this->buildOptions(
                $request->maxTokens,
                $request->temperature,
                $extra + $this->providerMetadataOptions($request->metadata),
            );
            $platform = $this->getPlatform($request->configuration);
            $result = $this->invoke($platform, $request->configuration->model, $messages, $options);

            if ($request->stream) {
                $streamIterator = new StreamChunkIterator(
                    $result->asStream(),
                    $request->configuration,
                );
                return new ToolCallingResponse('', streamIterator: $streamIterator);
            }

            $usage = $this->extractUsage($result, $request->configuration);
            $rawResponse = $this->extractRawResponse($result);
            $content = $this->resolveTextContent($result);
            $toolCalls = $this->rejectUndeclaredToolCalls(
                $this->extractToolCallsFromRawResponse($rawResponse),
                $request->tools,
            );

            return new ToolCallingResponse($content, $toolCalls, $usage, $rawResponse);
        } catch (\Throwable $e) {
            return new ToolCallingResponse('', [], errors: [$this->describeError($e, $request->configuration)]);
        }
    }

    public function processEmbeddingRequest(EmbeddingRequest $request): EmbeddingResponse
    {
        $model = $request->model !== '' ? $request->model : $request->configuration->model;

        $options = [];
        if ($request->dimensions > 0) {
            $options['dimensions'] = $request->dimensions;
        }

        try {
            $platform = $this->getPlatform($request->configuration);
            $result = $platform->invoke($model, $request->input, $options);
            $usage = $this->extractUsage($result, $request->configuration);
            $rawResponse = $this->extractRawResponse($result);

            $embeddings = [];
            foreach ($result->asVectors() as $vector) {
                if (is_object($vector) && method_exists($vector, 'getData')) {
                    $embeddings[] = $vector->getData();
                } elseif (is_array($vector)) {
                    $embeddings[] = $vector;
                }
            }

            return new EmbeddingResponse($embeddings, $usage, $rawResponse);
        } catch (\Throwable $e) {
            return new EmbeddingResponse(errors: [$this->describeError($e, $request->configuration)]);
        }
    }

    /**
     * Generate one or more images from a prompt, optionally guided by a
     * reference image (image-to-image / style transfer).
     */
    public function processImageGenerationRequest(ImageGenerationRequest $request): ImageGenerationResponse
    {

        $options = $request->options;
        if ($request->count > 1) {
            $options['n'] = $request->count;
        }
        if ($request->referenceImageData !== '') {
            $options['image'] = Image::fromDataUrl(
                'data:' . $request->referenceMimeType . ';base64,' . $request->referenceImageData,
            );
        }

        try {
            $platform = $this->getPlatform($request->configuration);
            $result = $platform->invoke($request->configuration->model, $request->prompt, $options);
            $images = $this->extractImages($result);
            if ($images === []) {
                return new ImageGenerationResponse(errors: ['Provider returned no image data.']);
            }

            $usage = $this->extractUsage($result, $request->configuration);
            $rawResponse = $this->extractRawResponse($result);
            return new ImageGenerationResponse($images, $usage, $rawResponse);
        } catch (\Throwable $e) {
            return new ImageGenerationResponse(errors: [$this->describeError($e, $request->configuration)]);
        }
    }

    /**
     * @return list<GeneratedImage>
     */
    private function extractImages(object $result): array
    {
        $resolved = method_exists($result, 'getResult') ? $result->getResult() : $result;
        $parts = $resolved instanceof MultiPartResult ? $resolved->getContent() : [$resolved];

        $images = [];
        foreach ($parts as $part) {
            if ($part instanceof BinaryResult) {
                $images[] = GeneratedImage::fromBase64($part->toBase64(), $part->getMimeType() ?? 'image/png');
            }
        }
        return $images;
    }

    /**
     * Lazily create and cache a Provider instance per provider configuration.
     */
    private function getPlatform(ProviderConfiguration $config): ProviderInterface
    {
        $cacheKey = $config->uid > 0 ? (string)$config->uid : md5($config->apiKey . $config->endpoint . $config->model);
        if (!isset($this->platforms[$cacheKey])) {
            $factoryClass = $this->factoryClass;
            $this->platforms[$cacheKey] = $factoryClass::createProvider(...$this->buildFactoryArguments($config));
        }
        return $this->platforms[$cacheKey];
    }

    /**
     * A bridge declaring both parameters gets both. Unmigrated rows still carry
     * their endpoint in api_key, so the credential is dropped when it would
     * only repeat the endpoint.
     *
     * @return array<string, mixed>
     */
    private function buildFactoryArguments(ProviderConfiguration $config): array
    {
        $arguments = [];
        if ($this->factoryAcceptsEndpoint && $config->endpoint !== '') {
            $arguments[$this->endpointParam] = $config->getRequestEndpoint();
        }
        // A credential that belongs in the URL is already in it, and such a host
        // rejects a bearer token, so it must not go out twice.
        if ($this->factoryAcceptsApiKey
            && $config->apiKey !== ''
            && $config->apiKey !== $config->endpoint
            && !$config->expectsCredentialInUrl()
        ) {
            $arguments['apiKey'] = $config->apiKey;
        }

        if ($arguments === []) {
            // Fall back to one argument so the failure surfaces as the
            // provider's own error, not an ArgumentCountError.
            $arguments = $this->factoryParam === 'endpoint'
                ? [$this->endpointParam => $config->endpoint ?: $config->apiKey]
                : ['apiKey' => $config->apiKey];
        }

        // Dispatched after the fallback, so a client never stands in for the
        // argument the factory requires.
        if ($this->factoryAcceptsHttpClient) {
            $event = new ModifySymfonyAiHttpClientEvent($config);
            GeneralUtility::makeInstance(EventDispatcherInterface::class)->dispatch($event);
            if ($event->getHttpClient() !== null) {
                $arguments['httpClient'] = $event->getHttpClient();
            }
        }

        return $arguments;
    }

    private function toTextResponse(object $result, ProviderConfiguration $config): TextResponse
    {
        $content = $this->resolveTextContent($result);
        $usage = $this->extractUsage($result, $config);
        $rawResponse = $this->extractRawResponse($result);

        if ($content === '') {
            return new TextResponse('', $usage, $rawResponse, errors: ['Provider returned an empty response.']);
        }

        return new TextResponse($content, $usage, $rawResponse);
    }

    private function resolveTextContent(object $result): string
    {
        try {
            return trim($result->asText(), '"\'');
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * Extract token usage from Symfony AI's metadata and map to AiM's AiUsageStatistics.
     *
     * Maps:
     *   TokenUsage::getPromptTokens()     -> promptTokens
     *   TokenUsage::getCompletionTokens() -> completionTokens
     *   TokenUsage::getThinkingTokens()   -> reasoningTokens
     *   TokenUsage::getCachedTokens()     -> cachedTokens
     *   Raw API response 'model'          -> modelUsed
     *   Raw API response 'usage'          -> rawUsage
     *   Raw API response '*_duration'     -> rawUsage (Ollama's native API reports timings at the top level)
     */
    private function extractUsage(object $result, ProviderConfiguration $config): AiUsageStatistics
    {
        $resolved = method_exists($result, 'getResult') ? $result->getResult() : $result;
        $tokenUsage = $resolved->getMetadata()->get('token_usage');
        if (!$tokenUsage instanceof TokenUsageInterface) {
            // Fallback: extract from raw API response (e.g. OpenAI embeddings
            // where Symfony AI's ResultConverter has no TokenUsageExtractor)
            return $this->extractUsageFromRawResponse($result, $config);
        }

        $promptTokens = $tokenUsage->getPromptTokens() ?? 0;
        $completionTokens = $tokenUsage->getCompletionTokens() ?? 0;
        $cachedTokens = $tokenUsage->getCachedTokens() ?? 0;
        $reasoningTokens = $tokenUsage->getThinkingTokens() ?? 0;

        $inputCost = (float)$config->get('input_token_cost', 0);
        $outputCost = (float)$config->get('output_token_cost', 0);
        $cost = (($promptTokens / 1_000_000) * $inputCost)
            + (($completionTokens / 1_000_000) * $outputCost);

        $rawResponse = $this->extractRawResponse($result);

        return new AiUsageStatistics(
            promptTokens: $promptTokens,
            completionTokens: $completionTokens,
            cost: $cost,
            cachedTokens: $cachedTokens,
            reasoningTokens: $reasoningTokens,
            modelUsed: (string)($rawResponse['model'] ?? ''),
            systemFingerprint: (string)($rawResponse['system_fingerprint'] ?? ''),
            rawUsage: ($rawResponse['usage'] ?? []) + self::extractTimings($rawResponse),
        );
    }

    /**
     * Ollama reports its timings (nanoseconds) at the top level of the response.
     *
     * @return array<string, int>
     */
    private static function extractTimings(array $rawResponse): array
    {
        $timings = [];
        foreach (['total_duration', 'load_duration', 'prompt_eval_duration', 'eval_duration'] as $key) {
            if (is_int($rawResponse[$key] ?? null)) {
                $timings[$key] = $rawResponse[$key];
            }
        }
        return $timings;
    }

    private function extractUsageFromRawResponse(object $result, ProviderConfiguration $config): AiUsageStatistics
    {
        $rawResponse = $this->extractRawResponse($result);
        $usage = $rawResponse['usage'] ?? [];
        $promptTokens = (int)($usage['prompt_tokens'] ?? $usage['input_tokens'] ?? 0);
        $completionTokens = (int)($usage['completion_tokens'] ?? $usage['output_tokens'] ?? 0);
        $inputCost = (float)$config->get('input_token_cost', 0);
        $outputCost = (float)$config->get('output_token_cost', 0);

        return new AiUsageStatistics(
            promptTokens: $promptTokens,
            completionTokens: $completionTokens,
            cost: (($promptTokens / 1_000_000) * $inputCost) + (($completionTokens / 1_000_000) * $outputCost),
            modelUsed: (string)($rawResponse['model'] ?? ''),
            rawUsage: $usage,
        );
    }

    private function extractRawResponse(object $result): array
    {
        try {
            $rawResult = $result->getRawResult();
            if ($rawResult !== null && method_exists($rawResult, 'getData')) {
                return $rawResult->getData();
            }
        } catch (\Throwable) {
        }
        return [];
    }

    /**
     * Drops tool calls naming a tool this request never declared. Arguments are
     * left alone; validating those is the consumer's job.
     *
     * @param list<ToolCall> $toolCalls
     * @param list<ToolDefinition> $tools
     * @return list<ToolCall>
     */
    private function rejectUndeclaredToolCalls(array $toolCalls, array $tools): array
    {
        if ($toolCalls === []) {
            return $toolCalls;
        }

        $declared = array_map(static fn(ToolDefinition $tool): string => $tool->name, $tools);

        $kept = array_values(array_filter(
            $toolCalls,
            static fn(ToolCall $call): bool => in_array($call->name, $declared, true),
        ));

        if (count($kept) !== count($toolCalls)) {
            // Loud rather than silent, so a bridge reporting names in an unexpected shape is visible.
            $dropped = array_diff(
                array_map(static fn(ToolCall $call): string => $call->name, $toolCalls),
                $declared,
            );
            GeneralUtility::makeInstance(LogManager::class)
                ->getLogger(self::class)
                ->warning(sprintf(
                    'Dropped %d tool call(s) naming undeclared tool(s) "%s". Declared: "%s".',
                    count($toolCalls) - count($kept),
                    implode('", "', $dropped),
                    implode('", "', $declared),
                ));
        }

        return $kept;
    }

    /**
     * Extract tool calls from the raw API response.
     *
     * Handles multiple API formats:
     * - OpenAI Responses API (output[].function_call)
     * - OpenAI Chat Completions API (choices[].message.tool_calls)
     * - Anthropic (content[].tool_use)
     *
     * @return list<ToolCall>
     */
    private function extractToolCallsFromRawResponse(array $rawResponse): array
    {
        $toolCalls = [];

        // OpenAI Responses API format
        foreach ($rawResponse['output'] ?? [] as $output) {
            if (($output['type'] ?? '') === 'function_call') {
                $toolCalls[] = new ToolCall(
                    $output['call_id'] ?? $output['id'] ?? '',
                    $output['name'] ?? '',
                    $output['arguments'] ?? '{}',
                );
            }
        }
        if ($toolCalls !== []) {
            return $toolCalls;
        }

        // OpenAI Chat Completions API format
        foreach ($rawResponse['choices'] ?? [] as $choice) {
            foreach ($choice['message']['tool_calls'] ?? [] as $call) {
                $toolCalls[] = new ToolCall(
                    $call['id'] ?? '',
                    $call['function']['name'] ?? '',
                    $call['function']['arguments'] ?? '{}',
                );
            }
        }
        if ($toolCalls !== []) {
            return $toolCalls;
        }

        // Anthropic format
        foreach ($rawResponse['content'] ?? [] as $block) {
            if (($block['type'] ?? '') === 'tool_use') {
                $toolCalls[] = new ToolCall(
                    $block['id'] ?? '',
                    $block['name'] ?? '',
                    json_encode($block['input'] ?? [], JSON_THROW_ON_ERROR),
                );
            }
        }

        return $toolCalls;
    }

    /**
     * Multimodal user content (see UserMessage) as Symfony AI content parts.
     *
     * @param list<array{type: string, text?: string, mimeType?: string, data?: string}> $parts
     * @return list<Text|Image>
     */
    private function toUserContent(array $parts): array
    {
        $content = [];
        foreach ($parts as $part) {
            if (($part['type'] ?? '') === 'image' && ($part['data'] ?? '') !== '') {
                $content[] = Image::fromDataUrl('data:' . ($part['mimeType'] ?? 'image/png') . ';base64,' . $part['data']);
            } elseif (($part['text'] ?? '') !== '') {
                $content[] = new Text($part['text']);
            }
        }
        return $content;
    }

    /**
     * Convert AiM messages to a Symfony AI MessageBag.
     *
     * With $nativeToolProtocol enabled, assistant messages carrying tool calls
     * and tool(-result) messages are mapped to Symfony AI's native message
     * types, so each bridge serialises its provider-specific round-trip shape
     * (tool_use/tool_result blocks on Anthropic, function_call/
     * function_call_output items on the OpenAI Responses API, functionCall/
     * functionResponse parts on Gemini, nested tool_calls/tool messages on the
     * Chat Completions dialect).
     *
     * Native tool blocks are only valid when the request also defines tools —
     * providers reject or blank a tool exchange without a tools option. Only
     * processToolCallingRequest() enables this; requests without tools keep
     * flattening tool messages to plain text turns.
     *
     * Providers require the assistant turn that requested a tool call to
     * precede the corresponding result, so callers passing tool results must
     * keep that assistant message (with its tool calls) in the history.
     *
     * @param list<AbstractMessage> $aiMessages
     * @param list<ToolResult> $toolResults
     */
    private function buildMessageBag(
        array $aiMessages,
        string $systemPrompt,
        bool $nativeToolProtocol = false,
        array $toolResults = [],
    ): MessageBag {
        $messages = [];
        if ($systemPrompt !== '') {
            $messages[] = Message::forSystem($systemPrompt);
        }
        // Tool calls seen in assistant turns, keyed by id, so tool results can
        // reference the full call (Gemini needs the tool name in the response).
        $seenToolCalls = [];
        foreach ($aiMessages as $msg) {
            $content = is_string($msg->content) ? $msg->content : '';
            if ($nativeToolProtocol && $msg instanceof AssistantMessage && $msg->toolCalls !== []) {
                $parts = $content !== '' ? [$content] : [];
                foreach ($msg->toolCalls as $call) {
                    $seenToolCalls[$call->id] = $this->toSymfonyToolCall($call);
                    $parts[] = $seenToolCalls[$call->id];
                }
                $messages[] = Message::ofAssistant(...$parts);
                continue;
            }
            if ($nativeToolProtocol && $msg instanceof ToolMessage) {
                $messages[] = Message::ofToolCall(
                    $seenToolCalls[$msg->toolCallId] ?? new SymfonyToolCall($msg->toolCallId, ''),
                    $content,
                );
                continue;
            }
            if ($msg->role === 'user' && is_array($msg->content)) {
                $messages[] = Message::ofUser(...$this->toUserContent($msg->content));
                continue;
            }
            $messages[] = match ($msg->role) {
                'system' => Message::forSystem($content),
                'assistant' => Message::ofAssistant($content),
                default => Message::ofUser($content),
            };
        }
        foreach ($toolResults as $toolResult) {
            $messages[] = Message::ofToolCall(
                $seenToolCalls[$toolResult->toolCallId]
                    ?? new SymfonyToolCall($toolResult->toolCallId, $toolResult->name),
                $toolResult->output,
            );
        }
        return new MessageBag(...$messages);
    }

    private function toSymfonyToolCall(ToolCall $call): SymfonyToolCall
    {
        return new SymfonyToolCall($call->id, $call->name, $call->getDecodedArguments());
    }

    /**
     * Invoke the platform and force the deferred result, so a request the API
     * rejects fails here rather than later while reading the result.
     *
     * Newer models (Claude Opus 4.7+, Sonnet 5, OpenAI reasoning models, etc.)
     * reject sampling options with a 400. When the error names one of the
     * SAMPLING_HINTS the request carries, it is retried once without them.
     */
    private function invoke(ProviderInterface $platform, string $model, MessageBag $messages, array $options): DeferredResult
    {
        try {
            $result = $platform->invoke($model, $messages, $options);
            $result->getResult();
            return $result;
        } catch (BadRequestException $e) {
            $rejected = array_filter(
                self::SAMPLING_HINTS,
                static fn(string $hint): bool => array_key_exists($hint, $options) && str_contains($e->getMessage(), $hint),
            );
            if ($rejected === []) {
                throw $e;
            }
            $result = $platform->invoke($model, $messages, array_diff_key($options, array_flip($rejected)));
            $result->getResult();
            return $result;
        }
    }

    /**
     * The `metadata` and `safety_identifier` options a caller set through
     * ProviderMetadata, for a bridge whose API takes them. Every other bridge
     * gets none, since an unknown body field fails the request there.
     *
     * @param array<array-key, mixed> $requestMetadata
     * @return array<string, mixed>
     */
    private function providerMetadataOptions(array $requestMetadata): array
    {
        if (!$this->acceptsProviderMetadata) {
            return [];
        }
        $dropped = [];
        $options = ProviderMetadata::toProviderOptions($requestMetadata, $dropped);
        if ($dropped !== []) {
            GeneralUtility::makeInstance(LogManager::class)
                ->getLogger(self::class)
                ->warning('Left out provider metadata: ' . implode(' ', $dropped));
        }
        return $options;
    }

    /**
     * Whether a bridge sends `metadata` and `safety_identifier` on: the OpenAI
     * Responses API and the Open Responses bridge merge every option into the
     * request body as is.
     */
    public static function supportsProviderMetadata(string $factoryClass): bool
    {
        return str_contains($factoryClass, '\\Bridge\\OpenAi\\')
            || str_contains($factoryClass, '\\Bridge\\OpenResponses\\');
    }

    /**
     * Build the options array for platform->invoke(). A max tokens of 0 means
     * no limit, and temperature is only sent when the caller set one; in both
     * cases the provider default applies.
     */
    private function buildOptions(int $maxTokens, ?float $temperature, array $extra = []): array
    {
        $options = $extra;
        if ($maxTokens > 0) {
            $options = [$this->maxTokensKey => $maxTokens] + $options;
        }
        if ($temperature !== null) {
            $options['temperature'] = $temperature;
        }
        return $options;
    }

    /**
     * Resolve the max-tokens option key expected by a Symfony AI bridge.
     *
     * Each bridge keeps the option naming convention of its underlying API:
     *   - Gemini uses camelCase (Google REST API: "maxOutputTokens")
     *   - OpenAI / OpenResponses use snake_case "max_output_tokens"
     *   - Anthropic / Mistral / Ollama and most others use legacy "max_tokens"
     */
    public static function resolveMaxTokensKey(string $factoryClass): string
    {
        if (str_contains($factoryClass, '\\Bridge\\Gemini\\')) {
            return 'maxOutputTokens';
        }
        if (str_contains($factoryClass, '\\Bridge\\OpenAi\\')
            || str_contains($factoryClass, '\\Bridge\\OpenResponses\\')
        ) {
            return 'max_output_tokens';
        }
        return 'max_tokens';
    }
}
