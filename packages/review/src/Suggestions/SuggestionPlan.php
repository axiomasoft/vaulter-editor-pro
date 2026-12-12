<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Suggestions;

use Packman\Attributes\Internal;
use Vaulter\EditorPro\Review\Anchors\SnapshotAnchorResolver;
use Vaulter\EditorPro\Review\Data\TextSuggestion;
use Vaulter\EditorPro\Review\Enums\SuggestionKind;
use Vaulter\EditorPro\Review\Exceptions\SuggestionConflictException;

/** One decision in base-document coordinates. Keep the original order for validation and conflict reporting. */
#[Internal]
final readonly class SuggestionPlan
{
    /** @var list<TextSuggestion> */
    private array $ordered;

    /** @param array<string, TextSuggestion> $selected */
    public function __construct(
        private array $selected,
        private SuggestionOverlapDetector $overlapDetector,
    ) {
        $ordered = array_values($selected);
        usort($ordered, static function (TextSuggestion $a, TextSuggestion $b): int {
            $blockOrder = $a->targetBlockId <=> $b->targetBlockId;

            return $blockOrder !== 0 ? $blockOrder : ([$b->from, $b->to] <=> [$a->from, $a->to]);
        });

        $this->ordered = $ordered;
    }

    /**
     * @param  array<string, mixed>|null  $settledDoc
     * @return ($settledDoc is null ? null : array{doc: array<string, mixed>, destroyedBlockIds: list<string>})
     */
    public function apply(int $schemaVersion, ?array $settledDoc, SnapshotStructuralEdit $editor): ?array
    {
        $rows = array_values($this->selected);
        foreach ($rows as $row) {
            if ($row->conflicted || $row->parentId !== null || $row->schemaVersion !== $schemaVersion) {
                throw new SuggestionConflictException('Refresh the target or resolve its conflict or parent before accepting.');
            }
        }

        $count = count($rows);
        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                if ($this->overlapDetector->overlaps($rows[$i], $rows[$j], doc: $settledDoc)) {
                    throw new SuggestionConflictException('A decision cannot accept overlapping edits together.');
                }
            }
        }

        if ($settledDoc === null) {
            return null;
        }

        $doc = $settledDoc;
        $destroyed = [];
        foreach ($this->ordered as $row) {
            $applied = $editor->apply($doc, $row);
            $doc = $applied['doc'];
            $destroyed = [...$destroyed, ...$applied['destroyedBlockIds']];
        }

        return ['doc' => $doc, 'destroyedBlockIds' => array_values(array_unique($destroyed))];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function textEffects(): array
    {
        $effects = [];
        foreach ($this->ordered as $row) {
            $effects[] = [
                'effect' => 'replace_exact',
                'block_id' => $row->targetBlockId,
                'expected' => $row->before,
                'replacement' => $row->after,
                'from_utf16' => $row->from,
                'to_utf16' => $row->to,
            ];
        }

        return $effects;
    }

    /**
     * @param  list<string>  $destroyedBlockIds
     * @param  array<string, mixed>|null  $doc
     * @return array{from: int, to: int, parent: ?string, conflicted: bool, conflictReason: ?string, conflictWithId: ?string, payload: array<string, mixed>|null}
     */
    public function rebase(TextSuggestion $row, array $destroyedBlockIds, ?array $doc): array
    {
        $isSplit = $row->kind === SuggestionKind::BlockSplit->value;
        $baseFrom = $isSplit ? SnapshotStructuralEdit::blockSplitOffset($row->payload, $row->from) : $row->from;
        $from = $baseFrom;
        $to = $isSplit ? $from : $row->to;
        $parent = $row->parentId;
        $conflicted = $row->conflicted;
        $conflictReason = $row->conflictReason;
        $conflictWithId = $row->conflictWithId;

        foreach ($this->ordered as $edit) {
            if ($parent === $edit->id && $edit->targetBlockId === $row->targetBlockId) {
                $parent = null;
                $from += $edit->from;
                $to += $edit->from;

                continue;
            }
            if ($parent === null && ! $conflicted) {
                if ($this->overlapDetector->overlaps($row, $edit, $destroyedBlockIds, $doc)) {
                    $conflicted = true;
                    $conflictReason = 'overlap_conflict';
                    $conflictWithId = $edit->id;
                } elseif ($this->hasTextRange($row) && ! $edit->isStructural()
                    && $edit->targetBlockId === $row->targetBlockId && $edit->to <= $baseFrom) {
                    $shift = SnapshotAnchorResolver::utf16Length($edit->after) - ($edit->to - $edit->from);
                    $from += $shift;
                    $to += $shift;
                }
            }
        }

        $payload = null;
        if ($isSplit && $from !== $baseFrom && isset($row->payload['offset_utf16'])) {
            $payload = $row->payload;
            $payload['offset_utf16'] = $from;
        }

        return [
            'from' => $from,
            'to' => $to,
            'parent' => $parent,
            'conflicted' => $conflicted,
            'conflictReason' => $conflictReason,
            'conflictWithId' => $conflictWithId,
            'payload' => $payload,
        ];
    }

    private function hasTextRange(TextSuggestion $row): bool
    {
        return ! $row->isStructural()
            || $row->kind === SuggestionKind::BlockSplit->value
            || $row->kind === SuggestionKind::MarkChange->value
            || ($row->kind === SuggestionKind::AttrChange->value && ($row->payload['node_type'] ?? null) === 'link');
    }
}
