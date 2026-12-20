<?php

declare(strict_types=1);

/*
 * This file is part of TYPO3 CMS-based extension "aim" by b13.
 *
 * It is free software; you can redistribute it and/or modify it under
 * the terms of the GNU General Public License, either version 2
 * of the License, or any later version.
 */

namespace B13\Aim\Tests\Unit\Provider\SymfonyAi;

use B13\Aim\Domain\Model\ProviderConfiguration;
use B13\Aim\Provider\SymfonyAi\Event\ModifySymfonyAiHttpClientEvent;
use B13\Aim\Provider\SymfonyAi\SymfonyAiPlatformAdapter;
use B13\Aim\Request\ConversationRequest;
use B13\Aim\Request\Message\UserMessage;
use B13\Aim\Request\ProviderMetadata;
use B13\Aim\Request\TextGenerationRequest;
use B13\Aim\Request\ToolCallingRequest;
use B13\Aim\Request\ToolDefinition;
use B13\Aim\Request\TranslationRequest;
use B13\Aim\Request\VisionRequest;
use B13\Aim\Tests\Unit\Provider\Fixtures\ResponsesFactoryWithoutProviderMetadata;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\AI\Platform\Bridge\OpenResponses\Factory as OpenResponsesFactory;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * Metadata and safety identifier set on an AiM request arrive in the body the
 * Open Responses bridge sends, and nothing changes when neither is set.
 */
final class ProviderMetadataRequestBodyTest extends UnitTestCase
{
    /** @var list<array<string, mixed>> */
    private array $sentBodies = [];

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = 'test-encryption-key';
        $this->sentBodies = [];
    }

    /**
     * @return iterable<string, array{\Closure(SymfonyAiPlatformAdapter, ProviderConfiguration, array<array-key, mixed>): object}>
     */
    public static function requestTypeProvider(): iterable
    {
        yield 'vision' => [static fn(SymfonyAiPlatformAdapter $adapter, ProviderConfiguration $configuration, array $metadata): object => $adapter->processVisionRequest(new VisionRequest(
            configuration: $configuration,
            imageData: base64_encode('fake-image'),
            mimeType: 'image/jpeg',
            prompt: 'Describe the image.',
            metadata: $metadata,
        ))];
        yield 'text generation' => [static fn(SymfonyAiPlatformAdapter $adapter, ProviderConfiguration $configuration, array $metadata): object => $adapter->processTextGenerationRequest(new TextGenerationRequest(
            configuration: $configuration,
            prompt: 'Write a headline.',
            metadata: $metadata,
        ))];
        yield 'translation' => [static fn(SymfonyAiPlatformAdapter $adapter, ProviderConfiguration $configuration, array $metadata): object => $adapter->processTranslationRequest(new TranslationRequest(
            configuration: $configuration,
            text: 'Hallo',
            sourceLanguage: 'de',
            targetLanguage: 'en',
            metadata: $metadata,
        ))];
        yield 'conversation' => [static fn(SymfonyAiPlatformAdapter $adapter, ProviderConfiguration $configuration, array $metadata): object => $adapter->processConversationRequest(new ConversationRequest(
            configuration: $configuration,
            messages: [new UserMessage('Hi')],
            metadata: $metadata,
        ))];
        yield 'tool calling' => [static fn(SymfonyAiPlatformAdapter $adapter, ProviderConfiguration $configuration, array $metadata): object => $adapter->processToolCallingRequest(new ToolCallingRequest(
            configuration: $configuration,
            messages: [new UserMessage('Hi')],
            tools: [new ToolDefinition(name: 'get_page', description: 'Returns a page', parameters: ['type' => 'object', 'properties' => []])],
            metadata: $metadata,
        ))];
    }

    /**
     * @param \Closure(SymfonyAiPlatformAdapter, ProviderConfiguration, array<array-key, mixed>): object $send
     */
    #[Test]
    #[DataProvider('requestTypeProvider')]
    public function requestSendsMetadataAndHashedSafetyIdentifier(\Closure $send): void
    {
        $response = $send($this->adapter(), $this->configuration(), [
            'extension' => 'descriptive_images',
            ProviderMetadata::METADATA => ['run_id' => 'run-42', 'languages' => 3],
            ProviderMetadata::SAFETY_IDENTIFIER => 'editor',
        ]);

        self::assertSame([], $response->errors);
        self::assertCount(1, $this->sentBodies);
        $body = $this->sentBodies[0];
        self::assertSame(['run_id' => 'run-42', 'languages' => '3'], $body['metadata']);
        self::assertSame(ProviderMetadata::hashSafetyIdentifier('editor'), $body['safety_identifier']);
        self::assertSame(64, strlen($body['safety_identifier']));
        self::assertStringNotContainsString('editor', json_encode($body, JSON_THROW_ON_ERROR));
        // AiM's own metadata stays inside AiM.
        self::assertArrayNotHasKey('extension', $body['metadata']);
    }

    #[Test]
    public function conversationRequestWithoutProviderMetadataSendsNeitherField(): void
    {
        $this->adapter()->processConversationRequest(new ConversationRequest(
            configuration: $this->configuration(),
            messages: [new UserMessage('Hi')],
            user: 'editor',
            metadata: ['extension' => 'some_extension'],
        ));

        self::assertCount(1, $this->sentBodies);
        self::assertArrayNotHasKey('metadata', $this->sentBodies[0]);
        self::assertArrayNotHasKey('safety_identifier', $this->sentBodies[0]);
    }

    #[Test]
    public function bridgesWithoutSupportSendNeitherField(): void
    {
        // Same request body format as Open Responses, but a bridge AiM does not
        // know to take the fields.
        $this->adapter(ResponsesFactoryWithoutProviderMetadata::class)->processConversationRequest(new ConversationRequest(
            configuration: $this->configuration(),
            messages: [new UserMessage('Hi')],
            metadata: [
                ProviderMetadata::METADATA => ['run_id' => 'run-42'],
                ProviderMetadata::SAFETY_IDENTIFIER => 'editor',
            ],
        ));

        self::assertCount(1, $this->sentBodies);
        self::assertArrayNotHasKey('metadata', $this->sentBodies[0]);
        self::assertArrayNotHasKey('safety_identifier', $this->sentBodies[0]);
    }

    #[Test]
    public function supportIsLimitedToOpenAiAndOpenResponses(): void
    {
        self::assertTrue(SymfonyAiPlatformAdapter::supportsProviderMetadata('Symfony\\AI\\Platform\\Bridge\\OpenAi\\Factory'));
        self::assertTrue(SymfonyAiPlatformAdapter::supportsProviderMetadata(OpenResponsesFactory::class));
        self::assertFalse(SymfonyAiPlatformAdapter::supportsProviderMetadata('Symfony\\AI\\Platform\\Bridge\\Anthropic\\Factory'));
        self::assertFalse(SymfonyAiPlatformAdapter::supportsProviderMetadata('Symfony\\AI\\Platform\\Bridge\\Gemini\\Factory'));
        self::assertFalse(SymfonyAiPlatformAdapter::supportsProviderMetadata('Symfony\\AI\\Platform\\Bridge\\Ollama\\Factory'));
    }

    /**
     * @param class-string $factoryClass
     */
    private function adapter(string $factoryClass = OpenResponsesFactory::class): SymfonyAiPlatformAdapter
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->sentBodies[] = json_decode((string)$options['body'], true, 512, JSON_THROW_ON_ERROR);
            return new MockResponse(json_encode([
                'id' => 'resp_1',
                'object' => 'response',
                'model' => 'gpt-test',
                'status' => 'completed',
                'output' => [[
                    'type' => 'message',
                    'id' => 'msg_1',
                    'role' => 'assistant',
                    'status' => 'completed',
                    'content' => [['type' => 'output_text', 'text' => 'A red bicycle.', 'annotations' => []]],
                ]],
                'usage' => ['input_tokens' => 10, 'output_tokens' => 4, 'total_tokens' => 14],
            ], JSON_THROW_ON_ERROR), ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json']]);
        });

        GeneralUtility::addInstance(EventDispatcherInterface::class, new class ($client) implements EventDispatcherInterface {
            public function __construct(private readonly MockHttpClient $client) {}

            public function dispatch(object $event): object
            {
                if ($event instanceof ModifySymfonyAiHttpClientEvent) {
                    $event->setHttpClient($this->client);
                }
                return $event;
            }
        });

        return new SymfonyAiPlatformAdapter($factoryClass, 'endpoint');
    }

    private function configuration(): ProviderConfiguration
    {
        return new ProviderConfiguration([
            'ai_provider' => 'openresponses',
            'endpoint' => 'https://gateway.example.com',
            'api_key' => 'sk-test',
            'model' => 'gpt-test',
        ]);
    }
}
