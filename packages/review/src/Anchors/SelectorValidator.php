<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Anchors;

use JsonException;
use Packman\Attributes\Internal;
use Vaulter\EditorPro\Review\Configuration\ReviewOptions;
use Vaulter\EditorPro\Review\Data\CommentAnchorInput;
use Vaulter\EditorPro\Review\Exceptions\InvalidAnchorSelectorException;

/**
 * Validates and canonicalizes comment anchor payloads via {@see AnchorSelectorRegistry},
 * enforcing SQL bounds, JSON depth/size limits, and anti-spoofing rules across built-in
 * and Office-contributed selector codecs.
 */
#[Internal]
final readonly class SelectorValidator
{
    public const int MAX_SAFE_POSITION = 9007199254740991;

    /** Keys forbidden inside selector payloads to prevent client-side identity or status spoofing. */
    private const array FORBIDDEN_SPOOF_KEYS = [
        'author',
        'author_id',
        'author_type',
        'author_subject',
        'user_id',
        'created_by',
        'resolved_by',
        'resolved_at',
    ];

    public function __construct(
        private ReviewOptions $options,
        private ?AnchorSelectorRegistry $registry = null,
    ) {}

    /** @return array<string, mixed> sanitized canonical selector payload */
    public function validateAndNormalize(CommentAnchorInput $input): array
    {
        if ($input->generation < 0 || $input->generation > self::MAX_SAFE_POSITION) {
            throw InvalidAnchorSelectorException::because('generation must be within 0..9007199254740991.', 'invalid_generation');
        }
        if ($input->sourcePosition < 0 || $input->sourcePosition > self::MAX_SAFE_POSITION) {
            throw InvalidAnchorSelectorException::because('source_position must be within 0..9007199254740991.', 'invalid_source_position');
        }
        if ($input->schemaVersion < 1) {
            throw InvalidAnchorSelectorException::because('schema_version must be positive.', 'invalid_schema_version');
        }
        $blockIdLen = strlen($input->blockId);
        if ($blockIdLen < 1 || $blockIdLen > 255 || trim($input->blockId) === '') {
            throw InvalidAnchorSelectorException::because('block_id must be a non-empty string up to 255 bytes.', 'invalid_block_id');
        }
        if (strlen($input->quoteText) > $this->options->maxQuoteBytes) {
            throw InvalidAnchorSelectorException::because('quote_text exceeds maximum configured length.', 'quote_too_large');
        }

        $this->assertJsonBounds($input->selectorPayload);
        $this->assertNoSpoofKeys($input->selectorPayload);

        $kind = $input->selectorKindName();
        $registry = $this->registry ?? AnchorSelectorRegistry::withBuiltins();
        $codec = $registry->forKind($kind);
        if ($codec === null) {
            throw InvalidAnchorSelectorException::because(
                sprintf('Unsupported selector_kind "%s".', $kind),
                'unsupported_selector_kind',
            );
        }

        $normalized = $codec->validateAndNormalize($input->selectorPayload, $input->blockId);
        $this->assertJsonBounds($normalized);
        $this->assertNoSpoofKeys($normalized);

        return $normalized;
    }

    /** @param array<string, mixed> $payload */
    private function assertJsonBounds(array $payload): void
    {
        if ($payload === []) {
            throw InvalidAnchorSelectorException::because('selector_payload must be a non-empty object.', 'empty_payload');
        }

        try {
            $encoded = json_encode($payload, JSON_THROW_ON_ERROR, $this->options->maxSelectorDepth);
        } catch (JsonException) {
            throw InvalidAnchorSelectorException::because(
                sprintf('selector_payload exceeds max JSON depth of %d or is invalid.', $this->options->maxSelectorDepth),
                'payload_depth',
            );
        }

        if (strlen($encoded) > $this->options->maxSelectorBytes) {
            throw InvalidAnchorSelectorException::because(
                sprintf('selector_payload exceeds %d bytes.', $this->options->maxSelectorBytes),
                'payload_too_large',
            );
        }
    }

    /** @param array<array-key, mixed> $payload */
    private function assertNoSpoofKeys(array $payload): void
    {
        foreach ($payload as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::FORBIDDEN_SPOOF_KEYS, true)) {
                throw InvalidAnchorSelectorException::because(
                    sprintf('selector_payload must not contain reserved identity key "%s".', $key),
                    'author_spoof_rejected',
                );
            }
            if (is_array($value)) {
                $this->assertNoSpoofKeys($value);
            }
        }
    }
}
