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

/**
 * Values a caller wants the provider itself to receive, as opposed to the
 * rest of a request's metadata, which stays inside AiM (logging, routing,
 * middlewares).
 *
 * Both travel as reserved keys of the request metadata, so every request type
 * and every middleware carries them without a new constructor argument:
 *
 *     $request = $request->withMetadata([
 *         ProviderMetadata::METADATA => ['run_id' => $runId],
 *         ProviderMetadata::SAFETY_IDENTIFIER => $backendUserName,
 *     ]);
 *
 * Only providers whose API takes them get them (OpenAI and Open Responses);
 * for any other provider, and when neither key is set, the request is sent
 * exactly as before.
 */
final class ProviderMetadata
{
    /** Request metadata key: key/value pairs sent as the provider's `metadata`. */
    public const METADATA = 'provider_metadata';

    /** Request metadata key: identifies the end user, sent as `safety_identifier`. */
    public const SAFETY_IDENTIFIER = 'safety_identifier';

    /** Limits of the OpenAI Responses API, which Open Responses shares. */
    public const MAX_PAIRS = 16;
    public const MAX_KEY_LENGTH = 64;
    public const MAX_VALUE_LENGTH = 512;

    /**
     * Merges request metadata as withMetadata() and the request builder do:
     * a later value replaces an earlier one, except for the provider metadata
     * pairs, which are merged pair by pair. Keys are kept as they are, numeric
     * ones included.
     *
     * @param array<array-key, mixed> $metadata
     * @param array<array-key, mixed> $additional
     * @return array<array-key, mixed>
     */
    public static function merge(array $metadata, array $additional): array
    {
        $merged = array_replace($metadata, $additional);
        if (is_array($metadata[self::METADATA] ?? null) && is_array($additional[self::METADATA] ?? null)) {
            $merged[self::METADATA] = array_replace($metadata[self::METADATA], $additional[self::METADATA]);
        }
        return $merged;
    }

    /**
     * The provider options for a request's metadata: `metadata` and
     * `safety_identifier`, each only when set.
     *
     * @param array<array-key, mixed> $requestMetadata
     * @param list<string> $dropped receives a reason for every pair left out
     * @return array{metadata?: array<string, string>, safety_identifier?: string}
     */
    public static function toProviderOptions(array $requestMetadata, array &$dropped = []): array
    {
        $options = [];

        $pairs = self::normalizePairs($requestMetadata[self::METADATA] ?? [], $dropped);
        if ($pairs !== []) {
            $options['metadata'] = $pairs;
        }

        $identifier = $requestMetadata[self::SAFETY_IDENTIFIER] ?? '';
        if (is_scalar($identifier) && (string)$identifier !== '') {
            $hashed = self::hashSafetyIdentifier((string)$identifier);
            if ($hashed === null) {
                $dropped[] = 'The safety identifier is left out because $GLOBALS[\'TYPO3_CONF_VARS\'][\'SYS\'][\'encryptionKey\'] is empty.';
            } else {
                $options['safety_identifier'] = $hashed;
            }
        }

        return $options;
    }

    /**
     * The identifier is hashed with the installation's encryption key, so no
     * user name or email address leaves the installation, the same user always
     * maps to the same value, and the result fits the 64-character limit.
     *
     * Without an encryption key the hash would be the same on every such
     * installation, so a user name could be guessed back: then there is none.
     */
    public static function hashSafetyIdentifier(string $identifier): ?string
    {
        $key = (string)($GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] ?? '');
        if ($key === '') {
            return null;
        }
        return hash_hmac('sha256', 'aim-safety-identifier:' . $identifier, $key);
    }

    /**
     * Keeps string keys with scalar values, as strings. A pair over the
     * provider's limits is left out rather than shortened, because a cut value
     * (a run id, say) would be wrong rather than incomplete. A null value
     * removes a pair set before, so it is left out without a warning.
     *
     * @param list<string> $dropped
     * @return array<string, string>
     */
    private static function normalizePairs(mixed $pairs, array &$dropped): array
    {
        if (!is_array($pairs)) {
            if ($pairs !== null && $pairs !== '') {
                $dropped[] = sprintf('"%s" must be an array of key/value pairs.', self::METADATA);
            }
            return [];
        }

        $normalized = [];
        foreach ($pairs as $key => $value) {
            if ($value === null) {
                continue;
            }
            // PHP turns a numeric key such as '123' into an int, and a list
            // would go out as a JSON array, which both APIs reject.
            if (!is_string($key)) {
                $dropped[] = sprintf('Key "%s" is numeric; keys must contain a non-digit.', $key);
                continue;
            }
            if ($key === '' || mb_strlen($key) > self::MAX_KEY_LENGTH) {
                $dropped[] = sprintf('Key "%s" is empty or longer than %d characters.', $key, self::MAX_KEY_LENGTH);
                continue;
            }
            if (is_bool($value)) {
                $value = $value ? 'true' : 'false';
            }
            if (!is_scalar($value)) {
                $dropped[] = sprintf('Value of "%s" is not a scalar.', $key);
                continue;
            }
            $value = (string)$value;
            if (mb_strlen($value) > self::MAX_VALUE_LENGTH) {
                $dropped[] = sprintf('Value of "%s" is longer than %d characters.', $key, self::MAX_VALUE_LENGTH);
                continue;
            }
            if (count($normalized) === self::MAX_PAIRS) {
                $dropped[] = sprintf('Key "%s" exceeds the limit of %d pairs.', $key, self::MAX_PAIRS);
                continue;
            }
            $normalized[$key] = $value;
        }
        return $normalized;
    }
}
