<?php

declare(strict_types=1);

/*
 * This file is part of TYPO3 CMS-based extension "aim" by b13.
 *
 * It is free software; you can redistribute it and/or modify it under
 * the terms of the GNU General Public License, either version 2
 * of the License, or any later version.
 */

namespace B13\Aim\Request;

use B13\Aim\Domain\Model\ProviderConfiguration;
use B13\Aim\Governance\PrivacyLevel;
use B13\Aim\Prompt\PromptFragmentScope;
use B13\Aim\Request\Concern\CarriesSystemPromptTrait;
use B13\Aim\Request\Message\AbstractMessage;

/**
 * Request for AI interactions that support tool/function calling.
 *
 * The AI model can decide to invoke defined tools, returning tool call
 * instructions instead of (or alongside) text content. The caller is
 * responsible for executing the tool and feeding results back.
 */
final class ToolCallingRequest implements AiRequestInterface, SupportsSystemPromptInterface
{
    use CarriesSystemPromptTrait;

    public function getPromptFragmentScope(): PromptFragmentScope
    {
        return PromptFragmentScope::ToolCalling;
    }

    /**
     * @param list<AbstractMessage> $messages Conversation messages
     * @param list<ToolDefinition> $tools Available tools the model may call
     * @param list<ToolResult> $toolResults Results from previously invoked tools (for multi-turn)
     * @param bool $stream Stream the response; text chunks yield via the response's
     *                     streamIterator, tool calls are collected on the iterator
     */
    public function __construct(
        public readonly ProviderConfiguration $configuration,
        public readonly array $messages,
        public readonly array $tools,
        public readonly string $systemPrompt = '',
        public readonly ?int $pageId = null,
        public readonly bool $disableAutomaticSystemPrompt = false,
        public readonly array $systemPromptOverride = [],
        public readonly array $toolResults = [],
        public readonly ?ResponseFormat $responseFormat = null,
        public readonly int $maxTokens = 1000,
        public readonly ?float $temperature = null,
        public readonly string $user = '',
        public readonly array $metadata = [],
        public readonly ?PrivacyLevel $privacyLevelOverride = null,
        public readonly bool $stream = false,
    ) {}

    public function getConfiguration(): ProviderConfiguration
    {
        return $this->configuration;
    }

    public function withConfiguration(ProviderConfiguration $configuration): static
    {
        return new static(...array_merge(
            get_object_vars($this),
            ['configuration' => $configuration],
        ));
    }

    public function withMetadata(array $additional): static
    {
        return new static(...array_merge(
            get_object_vars($this),
            ['metadata' => ProviderMetadata::merge($this->metadata, $additional)],
        ));
    }

    public function withPrivacyLevel(PrivacyLevel $level): static
    {
        return new static(...array_merge(
            get_object_vars($this),
            ['privacyLevelOverride' => $level],
        ));
    }

    public function getPrivacyLevelOverride(): ?PrivacyLevel
    {
        return $this->privacyLevelOverride;
    }
}
