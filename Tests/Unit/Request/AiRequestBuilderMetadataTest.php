<?php

declare(strict_types=1);

/*
 * This file is part of TYPO3 CMS-based extension "aim" by b13.
 *
 * It is free software; you can redistribute it and/or modify it under
 * the terms of the GNU General Public License, either version 2
 * of the License, or any later version.
 */

namespace B13\Aim\Tests\Unit\Request;

use B13\Aim\AiRequestBuilder;
use B13\Aim\Request\ProviderMetadata;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AiRequestBuilderMetadataTest extends TestCase
{
    #[Test]
    public function providerMetadataFromEveryCallIsKept(): void
    {
        $builder = $this->builder()
            ->providerMetadata(['run_id' => 'run-1'])
            ->metadata([ProviderMetadata::METADATA => ['instance' => 'abc']])
            ->providerMetadata(['batch' => 'x', 'run_id' => 'run-2'])
            ->safetyIdentifier('editor');

        $metadata = $this->metadataOf($builder);
        self::assertSame(['run_id' => 'run-2', 'instance' => 'abc', 'batch' => 'x'], $metadata[ProviderMetadata::METADATA]);
        self::assertSame('editor', $metadata[ProviderMetadata::SAFETY_IDENTIFIER]);
    }

    private function builder(): AiRequestBuilder
    {
        // Only the metadata setters are exercised, so the services stay unset.
        return (new \ReflectionClass(AiRequestBuilder::class))->newInstanceWithoutConstructor();
    }

    /**
     * @return array<array-key, mixed>
     */
    private function metadataOf(AiRequestBuilder $builder): array
    {
        return (new \ReflectionProperty(AiRequestBuilder::class, 'metadata'))->getValue($builder);
    }
}
