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

use B13\Aim\Request\ProviderMetadata;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ProviderMetadataTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = 'test-encryption-key';
    }

    #[Test]
    public function nothingSetGivesNoOptions(): void
    {
        self::assertSame([], ProviderMetadata::toProviderOptions([]));
        self::assertSame([], ProviderMetadata::toProviderOptions(['extension' => 'x', 'callerUser' => 'editor']));
        self::assertSame([], ProviderMetadata::toProviderOptions([
            ProviderMetadata::METADATA => [],
            ProviderMetadata::SAFETY_IDENTIFIER => '',
        ]));
    }

    #[Test]
    public function scalarValuesAreSentAsStrings(): void
    {
        $options = ProviderMetadata::toProviderOptions([
            ProviderMetadata::METADATA => ['run_id' => 'run-42', 'images' => 3, 'retry' => false, 'ratio' => 0.5],
        ]);

        self::assertSame(['metadata' => ['run_id' => 'run-42', 'images' => '3', 'retry' => 'false', 'ratio' => '0.5']], $options);
    }

    #[Test]
    public function pairsOverTheLimitsAreLeftOutAndReported(): void
    {
        $pairs = ['nested' => ['a' => 1], str_repeat('k', 65) => 'x', 'long' => str_repeat('v', 513)];
        for ($i = 1; $i <= 17; $i++) {
            $pairs['key' . $i] = 'v';
        }
        $dropped = [];

        $options = ProviderMetadata::toProviderOptions([ProviderMetadata::METADATA => $pairs], $dropped);

        self::assertCount(16, $options['metadata']);
        self::assertArrayNotHasKey('nested', $options['metadata']);
        self::assertArrayNotHasKey('long', $options['metadata']);
        self::assertArrayNotHasKey('key17', $options['metadata']);
        self::assertCount(4, $dropped);
    }

    #[Test]
    public function numericKeysAreLeftOutSoMetadataStaysAJsonObject(): void
    {
        $dropped = [];
        $options = ProviderMetadata::toProviderOptions(
            [ProviderMetadata::METADATA => ['x', '123' => 'y', 'run_id' => 'run-42']],
            $dropped,
        );

        self::assertSame(['metadata' => ['run_id' => 'run-42']], $options);
        self::assertCount(2, $dropped);

        $dropped = [];
        self::assertSame([], ProviderMetadata::toProviderOptions([ProviderMetadata::METADATA => ['x', 'y']], $dropped));
        self::assertCount(2, $dropped);
    }

    #[Test]
    public function withoutAnEncryptionKeyNoSafetyIdentifierIsSent(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = '';
        $dropped = [];

        $options = ProviderMetadata::toProviderOptions([
            ProviderMetadata::METADATA => ['run_id' => 'run-42'],
            ProviderMetadata::SAFETY_IDENTIFIER => 'editor',
        ], $dropped);

        self::assertSame(['metadata' => ['run_id' => 'run-42']], $options);
        self::assertNull(ProviderMetadata::hashSafetyIdentifier('editor'));
        self::assertCount(1, $dropped);
    }

    #[Test]
    public function mergeCombinesProviderMetadataPairsAndKeepsKeys(): void
    {
        $merged = ProviderMetadata::merge(
            ['extension' => 'a', 7 => 'seven', ProviderMetadata::METADATA => ['run_id' => 'run-1', 'n' => '1']],
            ['extension' => 'b', ProviderMetadata::METADATA => ['n' => '2', 'instance' => 'abc']],
        );

        self::assertSame([
            'extension' => 'b',
            7 => 'seven',
            ProviderMetadata::METADATA => ['run_id' => 'run-1', 'n' => '2', 'instance' => 'abc'],
        ], $merged);
    }

    #[Test]
    public function aNullValueRemovesAPairWithoutAWarning(): void
    {
        $metadata = ProviderMetadata::merge(
            [ProviderMetadata::METADATA => ['run_id' => 'run-1', 'batch' => 'x']],
            [ProviderMetadata::METADATA => ['batch' => null]],
        );
        $dropped = [];

        self::assertSame(['metadata' => ['run_id' => 'run-1']], ProviderMetadata::toProviderOptions($metadata, $dropped));
        self::assertSame([], $dropped);
    }

    #[Test]
    public function aNonArrayMetadataValueIsReported(): void
    {
        $dropped = [];
        self::assertSame([], ProviderMetadata::toProviderOptions([ProviderMetadata::METADATA => 'run-42'], $dropped));
        self::assertCount(1, $dropped);
    }

    #[Test]
    public function theSafetyIdentifierIsAStableHashThatDependsOnTheEncryptionKey(): void
    {
        $first = ProviderMetadata::toProviderOptions([ProviderMetadata::SAFETY_IDENTIFIER => 'editor@example.com']);
        $second = ProviderMetadata::toProviderOptions([ProviderMetadata::SAFETY_IDENTIFIER => 'editor@example.com']);

        self::assertSame($first, $second);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $first['safety_identifier']);

        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = 'another-installation';
        self::assertNotSame($first['safety_identifier'], ProviderMetadata::hashSafetyIdentifier('editor@example.com'));
    }
}
