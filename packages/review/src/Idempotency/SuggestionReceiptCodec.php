<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Idempotency;

use LogicException;
use Packman\Attributes\Internal;
use Vaulter\EditorPro\Review\Data\TextSuggestion;
use Vaulter\EditorPro\Review\Support\OfficeEvidence;
use Vaulter\EditorPro\Review\Support\Payload;
use Vaulter\EditorPro\Review\Support\ReceiptFields;
use Vaulter\Idempotency\ReceiptCodec;
use Vaulter\Idempotency\ResourceRef;

/** Captures the suggestion versions and status returned by the original write. */
#[Internal]
final readonly class SuggestionReceiptCodec implements ReceiptCodec
{
    public const string KIND = 'review.suggestion';

    public function __construct(private string $nodeId) {}

    public function kind(): string
    {
        return self::KIND;
    }

    public function version(): int
    {
        return 1;
    }

    public function encode(mixed $result): array
    {
        $single = $result instanceof TextSuggestion;
        $items = $single ? [$result] : $result;
        if (! is_array($items)) {
            throw new LogicException('Invalid suggestion result.');
        }
        $encoded = [];
        foreach ($items as $suggestion) {
            if (! $suggestion instanceof TextSuggestion) {
                throw new LogicException('Invalid suggestion result.');
            }
            $fields = get_object_vars($suggestion);
            $fields['decidedAt'] = $suggestion->decidedAt?->format(ReceiptFields::TIME_FORMAT);
            $encoded[] = $fields;
        }

        return ['single' => $single, 'items' => $encoded];
    }

    /** @return TextSuggestion|list<TextSuggestion> */
    public function decode(array $body, int $version): TextSuggestion|array
    {
        ReceiptFields::assertVersion($version, self::KIND);
        if (! is_array($body['items'] ?? null)) {
            throw new LogicException('Invalid suggestion receipt.');
        }
        $items = [];
        foreach ($body['items'] as $item) {
            if (! is_array($item)) {
                throw new LogicException('Invalid suggestion item in receipt.');
            }
            $items[] = $this->decodeItem($item);
        }

        return ($body['single'] ?? false) === true ? ($items[0] ?? throw new LogicException('Missing suggestion receipt item.')) : $items;
    }

    /** @param array<array-key, mixed> $fields */
    private function decodeItem(array $fields): TextSuggestion
    {
        $position = $fields['committedPosition'] ?? null;

        return new TextSuggestion(
            id: ReceiptFields::requireString($fields, 'id'),
            groupId: ReceiptFields::requireString($fields, 'groupId'),
            proposalId: ReceiptFields::optionalString($fields['proposalId'] ?? null),
            documentId: ReceiptFields::requireString($fields, 'documentId'),
            generation: ReceiptFields::requireInt($fields, 'generation'),
            basePosition: ReceiptFields::requireInt($fields, 'basePosition'),
            schemaVersion: ReceiptFields::requireInt($fields, 'schemaVersion'),
            authorSubject: ReceiptFields::requireString($fields, 'authorSubject'),
            kind: ReceiptFields::requireString($fields, 'kind'),
            targetBlockId: ReceiptFields::requireString($fields, 'targetBlockId'),
            from: ReceiptFields::requireInt($fields, 'from'),
            to: ReceiptFields::requireInt($fields, 'to'),
            parentId: ReceiptFields::optionalString($fields['parentId'] ?? null),
            conflicted: ($fields['conflicted'] ?? null) === true,
            before: ReceiptFields::requireString($fields, 'before'),
            after: ReceiptFields::requireString($fields, 'after'),
            state: ReceiptFields::requireString($fields, 'state'),
            version: ReceiptFields::requireInt($fields, 'version'),
            receiptId: ReceiptFields::optionalString($fields['receiptId'] ?? null),
            decidedBySubject: ReceiptFields::optionalString($fields['decidedBySubject'] ?? null),
            decidedAt: ReceiptFields::nullableTime($fields['decidedAt'] ?? null),
            targetSelector: is_array($fields['targetSelector'] ?? null) ? Payload::stringMap($fields['targetSelector']) : throw new LogicException('Invalid suggestion receipt object.'),
            payload: is_array($fields['payload'] ?? null) ? Payload::stringMap($fields['payload']) : throw new LogicException('Invalid suggestion receipt object.'),
            conflictReason: ReceiptFields::optionalString($fields['conflictReason'] ?? null),
            conflictWithId: ReceiptFields::optionalString($fields['conflictWithId'] ?? null),
            journalCommandId: ReceiptFields::optionalString($fields['journalCommandId'] ?? null),
            journalState: ReceiptFields::optionalString($fields['journalState'] ?? null),
            committedPosition: is_int($position) ? $position : null,
            officePhase: ReceiptFields::optionalString($fields['officePhase'] ?? null),
            officeEvidence: OfficeEvidence::read($fields['officeEvidence'] ?? null),
        );
    }

    public function resource(mixed $result): ResourceRef
    {
        return new ResourceRef('node', $this->nodeId);
    }
}
