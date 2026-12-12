<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Anchors;

use Packman\Attributes\Api;
use Packman\Attributes\Internal;
use Vaulter\EditorPro\Review\Data\CommentAnchorData;
use Vaulter\EditorPro\Review\Data\SnapshotResolutionResult;
use Vaulter\EditorPro\Review\Enums\AnchorState;
use Vaulter\EditorPro\Review\Enums\SelectorKind;

/**
 * Canonical UTF-16 resolver and remapper for `snapshot_utf16` range comment anchors.
 *
 * Uses exact UTF-16 code units (not UTF-8 bytes) to match ProseMirror/JS offsets,
 * applies `assoc = 0` / `-1` boundary rules on edits, narrows ranges on partial deletion,
 * and transitions to `detached` (preserving `quoteText` and `sourcePosition`) when
 * the target text is deleted or cannot be unambiguously remapped.
 */
#[Api(since: '1.0')]
final readonly class SnapshotAnchorResolver
{
    private const int CONTEXT_UTF16_LEN = 24;

    public static function utf16Length(string $text): int
    {
        if ($text === '') {
            return 0;
        }

        $be = mb_convert_encoding($text, 'UTF-16BE', 'UTF-8');

        return intdiv(strlen($be), 2);
    }

    public static function utf16Substr(string $text, int $start, int $length): string
    {
        if ($length <= 0 || $text === '') {
            return '';
        }

        $be = mb_convert_encoding($text, 'UTF-16BE', 'UTF-8');
        $total = intdiv(strlen($be), 2);
        $from = max(0, min($start, $total));
        $end = max($from, min($from + $length, $total));
        if ($end <= $from) {
            return '';
        }

        $slice = substr($be, $from * 2, ($end - $from) * 2);
        // A decoder's substitution character must never match a literal "?" in a manual selector.
        if (! mb_check_encoding($slice, 'UTF-16BE')) {
            return '';
        }

        return mb_convert_encoding($slice, 'UTF-8', 'UTF-16BE');
    }

    /**
     * Resolve or remap an anchor across a concrete snapshot document edit `(oldDoc -> newDoc)`.
     *
     * @param  array<string, mixed>  $oldDoc
     * @param  array<string, mixed>  $newDoc
     */
    public function resolveOnEdit(CommentAnchorData $anchor, array $oldDoc, array $newDoc): SnapshotResolutionResult
    {
        if (! self::resolvable($anchor)) {
            return self::unchanged($anchor);
        }

        return $this->resolveBlockEdit(
            $anchor,
            $this->findBlockTextById($oldDoc, $anchor->blockId),
            $this->findBlockTextById($newDoc, $anchor->blockId),
        );
    }

    /**
     * resolveOnEdit() over the anchor block's text in the old and the new document (null: no such block).
     */
    #[Internal]
    public function resolveBlockEdit(CommentAnchorData $anchor, ?string $oldText, ?string $newText): SnapshotResolutionResult
    {
        if (! self::resolvable($anchor)) {
            return self::unchanged($anchor);
        }

        if ($newText === null) {
            return $this->detach($anchor);
        }

        if ($oldText === null) {
            return $this->resolveBlock($anchor, $newText);
        }

        $bounds = $this->extractBounds($anchor->selectorPayload);
        if ($bounds === null) {
            return $this->detach($anchor);
        }
        [$from, $to] = $bounds;

        if ($oldText === $newText) {
            return $this->sameText($anchor, $oldText, $from, $to);
        }

        $newUnits = $this->toUtf16Units($newText);
        $hunks = $this->editHunks($this->toUtf16Units($oldText), $newUnits, 0);

        $newFrom = $this->mapThroughHunks($from, $hunks, false);
        $newTo = $this->mapThroughHunks($to, $hunks, true);

        if ($newFrom >= $newTo) {
            // Another copy in the old text could survive even when this range was deleted.
            if ($this->findUtf16Occurrences($oldText, $anchor->quoteText) === [$from]
                && self::utf16Substr($oldText, $from, $to - $from) === $anchor->quoteText) {
                return $this->recoverQuote($anchor, $newText, self::utf16Length($anchor->quoteText));
            }

            return $this->detach($anchor);
        }

        // Two different emoji can share a high surrogate. Such a partial match is
        // never a surviving quote and must not be persisted as a replacement glyph.
        if ($newTo > count($newUnits) || self::insidePair($newUnits, $newFrom) || self::insidePair($newUnits, $newTo)) {
            return $this->detach($anchor);
        }

        $newQuote = self::utf16Substr($newText, $newFrom, $newTo - $newFrom);
        if ($newQuote === '') {
            return $this->detach($anchor);
        }

        // A common prefix alone cannot distinguish the two copies in "word word" → "word".
        if ($newQuote === $anchor->quoteText) {
            $copies = count($this->findUtf16Occurrences($oldText, $newQuote));
            if ($copies > 1 && count($this->findUtf16Occurrences($newText, $newQuote)) < $copies) {
                return $this->detach($anchor);
            }
        }

        [$prefix, $suffix] = self::context($newUnits, $newFrom, $newTo);

        $updatedPayload = [
            'schema' => 1,
            'block_id' => $anchor->blockId,
            'from_utf16' => $newFrom,
            'to_utf16' => $newTo,
            'prefix' => $prefix,
            'suffix' => $suffix,
        ];

        $changed = $updatedPayload !== $anchor->selectorPayload || $newQuote !== $anchor->quoteText;

        return new SnapshotResolutionResult(
            state: AnchorState::Attached,
            selectorPayload: $updatedPayload,
            quoteText: $newQuote,
            changed: $changed,
        );
    }

    /**
     * Stateless reconciliation against a target TipTap document using `blockId`,
     * UTF-16 offsets, exact quote match, and prefix/suffix disambiguation.
     *
     * @param  array<string, mixed>  $doc
     */
    public function resolveStateless(CommentAnchorData $anchor, array $doc): SnapshotResolutionResult
    {
        if (! self::resolvable($anchor)) {
            return self::unchanged($anchor);
        }

        return $this->resolveBlock($anchor, $this->findBlockTextById($doc, $anchor->blockId));
    }

    /**
     * resolveStateless() over the anchor block's text in the target document (null: no such block).
     */
    #[Internal]
    public function resolveBlock(CommentAnchorData $anchor, ?string $text): SnapshotResolutionResult
    {
        if (! self::resolvable($anchor)) {
            return self::unchanged($anchor);
        }

        if ($text === null) {
            return $this->detach($anchor);
        }

        $bounds = $this->extractBounds($anchor->selectorPayload);
        if ($bounds === null) {
            return $this->detach($anchor);
        }
        [$from, $to] = $bounds;

        $quoteLen = self::utf16Length($anchor->quoteText);
        if ($quoteLen === 0) {
            return $this->detach($anchor);
        }

        // Exact slice still matches at recorded UTF-16 offsets.
        if (self::utf16Substr($text, $from, $to - $from) === $anchor->quoteText) {
            return new SnapshotResolutionResult(AnchorState::Attached, $anchor->selectorPayload, $anchor->quoteText, false);
        }

        return $this->recoverQuote($anchor, $text, $quoteLen);
    }

    private function recoverQuote(CommentAnchorData $anchor, string $text, int $quoteLen): SnapshotResolutionResult
    {
        $matches = $this->findUtf16Occurrences($text, $anchor->quoteText);
        if (count($matches) === 1) {
            return $this->remapToOffset($anchor, $text, $matches[0], $quoteLen);
        }

        if (count($matches) > 1) {
            $prefix = is_string($anchor->selectorPayload['prefix'] ?? null) ? $anchor->selectorPayload['prefix'] : '';
            $suffix = is_string($anchor->selectorPayload['suffix'] ?? null) ? $anchor->selectorPayload['suffix'] : '';
            $prefixLen = self::utf16Length($prefix);
            $suffixLen = self::utf16Length($suffix);

            if ($prefixLen > 0 || $suffixLen > 0) {
                $filtered = array_values(array_filter(
                    $matches,
                    static function (int $pos) use ($text, $prefix, $prefixLen, $suffix, $suffixLen, $quoteLen): bool {
                        $prefixOk = $prefixLen === 0
                            || ($pos >= $prefixLen && self::utf16Substr($text, $pos - $prefixLen, $prefixLen) === $prefix);
                        $suffixOk = $suffixLen === 0
                            || self::utf16Substr($text, $pos + $quoteLen, $suffixLen) === $suffix;

                        return $prefixOk && $suffixOk;
                    },
                ));

                if (count($filtered) === 1) {
                    return $this->remapToOffset($anchor, $text, $filtered[0], $quoteLen);
                }
            }
        }

        // Ambiguous or not found => detach without destroying quote_text or source_position.
        return $this->detach($anchor);
    }

    /** @param array<string, mixed> $doc */
    public function findBlockTextById(array $doc, string $blockId): ?string
    {
        return $this->walkFindBlock($doc, $blockId);
    }

    /** @param array<string, mixed> $node */
    private function walkFindBlock(array $node, string $blockId): ?string
    {
        $attrs = is_array($node['attrs'] ?? null) ? $node['attrs'] : [];
        if (($attrs['blockId'] ?? null) === $blockId) {
            return SnapshotBlockTexts::nodeText($node);
        }

        if (is_array($node['content'] ?? null)) {
            foreach ($node['content'] as $child) {
                if (is_array($child)) {
                    /** @var array<string, mixed> $child */
                    $found = $this->walkFindBlock($child, $blockId);
                    if ($found !== null) {
                        return $found;
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{0: int, 1: int}|null
     */
    private function extractBounds(array $payload): ?array
    {
        $from = $payload['from_utf16'] ?? null;
        $to = $payload['to_utf16'] ?? null;
        if (! is_int($from) || ! is_int($to) || $from < 0 || $to <= $from) {
            return null;
        }

        return [$from, $to];
    }

    /**
     * Hunks of a block rewrite, in order, as [delStart, delEnd, insLen] on the old text.
     * A shared interior of at least four UTF-16 units stays put, so two edits in one
     * block do not swallow the unchanged text between them. One short common letter
     * does not split a single replacement.
     *
     * @param  list<string>  $oldUnits
     * @param  list<string>  $newUnits
     * @return list<array{0: int, 1: int, 2: int}>
     */
    private function editHunks(array $oldUnits, array $newUnits, int $oldOffset): array
    {
        $prefix = 0;
        $minLen = min(count($oldUnits), count($newUnits));
        while ($prefix < $minLen && $oldUnits[$prefix] === $newUnits[$prefix]) {
            $prefix++;
        }
        if ($prefix > 0) {
            $oldUnits = array_slice($oldUnits, $prefix);
            $newUnits = array_slice($newUnits, $prefix);
            $oldOffset += $prefix;
        }

        $suffix = 0;
        $maxSuffix = min(count($oldUnits), count($newUnits));
        while ($suffix < $maxSuffix && $oldUnits[count($oldUnits) - 1 - $suffix] === $newUnits[count($newUnits) - 1 - $suffix]) {
            $suffix++;
        }
        if ($suffix > 0) {
            $oldUnits = array_slice($oldUnits, 0, count($oldUnits) - $suffix);
            $newUnits = array_slice($newUnits, 0, count($newUnits) - $suffix);
        }

        if ($oldUnits === [] && $newUnits === []) {
            return [];
        }
        if ($oldUnits === [] || $newUnits === []) {
            return [[$oldOffset, $oldOffset + count($oldUnits), count($newUnits)]];
        }

        $shared = $this->longestSharedSlice($oldUnits, $newUnits);
        if ($shared === null) {
            return [[$oldOffset, $oldOffset + count($oldUnits), count($newUnits)]];
        }
        [$oldStart, $newStart, $length] = $shared;
        $left = $this->editHunks(array_slice($oldUnits, 0, $oldStart), array_slice($newUnits, 0, $newStart), $oldOffset);
        $right = $this->editHunks(
            array_slice($oldUnits, $oldStart + $length),
            array_slice($newUnits, $newStart + $length),
            $oldOffset + $oldStart + $length,
        );

        return [...$left, ...$right];
    }

    /**
     * @param  list<string>  $oldUnits
     * @param  list<string>  $newUnits
     * @return array{0: int, 1: int, 2: int}|null
     */
    private function longestSharedSlice(array $oldUnits, array $newUnits): ?array
    {
        $oldCount = count($oldUnits);
        $newCount = count($newUnits);
        if ($oldCount === 0 || $newCount === 0 || $oldCount * $newCount > 250_000) {
            return null;
        }

        $bestLength = 0;
        $unique = false;
        $bestOld = 0;
        $bestNew = 0;
        $previous = array_fill(0, $newCount + 1, 0);
        for ($oldIndex = 1; $oldIndex <= $oldCount; $oldIndex++) {
            $current = array_fill(0, $newCount + 1, 0);
            for ($newIndex = 1; $newIndex <= $newCount; $newIndex++) {
                if ($oldUnits[$oldIndex - 1] !== $newUnits[$newIndex - 1]) {
                    continue;
                }
                $current[$newIndex] = $previous[$newIndex - 1] + 1;
                if ($current[$newIndex] > $bestLength) {
                    $unique = true;
                    $bestLength = $current[$newIndex];
                    $bestOld = $oldIndex - $bestLength;
                    $bestNew = $newIndex - $bestLength;
                } elseif ($current[$newIndex] === $bestLength) {
                    // Equal alignments cannot establish which copy survived the edit.
                    $unique = false;
                }
            }
            $previous = $current;
        }

        return $unique && $bestLength >= 4 ? [$bestOld, $bestNew, $bestLength] : null;
    }

    /**
     * @param  list<array{0: int, 1: int, 2: int}>  $hunks
     */
    private function mapThroughHunks(int $point, array $hunks, bool $isEnd): int
    {
        $shift = 0;
        foreach ($hunks as [$delStart, $delEnd, $insLen]) {
            $delta = $insLen - ($delEnd - $delStart);
            if ($delStart === $delEnd) {
                if ($isEnd ? $point <= $delStart : $point < $delStart) {
                    return $point + $shift;
                }
                $shift += $delta;

                continue;
            }
            if ($isEnd) {
                if ($point <= $delStart) {
                    return $point + $shift;
                }
                if ($point <= $delEnd) {
                    return $delStart + $shift;
                }
            } elseif ($point < $delStart) {
                return $point + $shift;
            } elseif ($point < $delEnd) {
                return $delStart + $shift + $insLen;
            }
            $shift += $delta;
        }

        return $point + $shift;
    }

    /** @return list<string> */
    private function toUtf16Units(string $text): array
    {
        if ($text === '') {
            return [];
        }

        $be = mb_convert_encoding($text, 'UTF-16BE', 'UTF-8');

        return str_split($be, 2);
    }

    /** @return list<int> */
    private function findUtf16Occurrences(string $haystack, string $needle): array
    {
        $hayBe = mb_convert_encoding($haystack, 'UTF-16BE', 'UTF-8');
        $neeBe = mb_convert_encoding($needle, 'UTF-16BE', 'UTF-8');
        if ($neeBe === '') {
            return [];
        }

        $offsets = [];
        $byteOffset = 0;
        $hayLen = strlen($hayBe);
        while ($byteOffset <= $hayLen) {
            $found = strpos($hayBe, $neeBe, $byteOffset);
            if ($found === false) {
                break;
            }
            if ($found % 2 === 0) {
                $offsets[] = intdiv($found, 2);
                $byteOffset = $found + 2;
            } else {
                $byteOffset = $found + 1;
            }
        }

        return $offsets;
    }

    private function sameText(CommentAnchorData $anchor, string $text, int $from, int $to): SnapshotResolutionResult
    {
        if ($to > self::utf16Length($text)) {
            return $this->detach($anchor);
        }

        return new SnapshotResolutionResult(
            state: AnchorState::Attached,
            selectorPayload: $anchor->selectorPayload,
            quoteText: $anchor->quoteText,
            changed: false,
        );
    }

    /** @param list<string> $units */
    private static function insidePair(array $units, int $offset): bool
    {
        return isset($units[$offset]) && (ord($units[$offset][0]) & 0xFC) === 0xDC;
    }

    /**
     * @param  list<string>  $units
     * @return array{string, string}
     */
    private static function context(array $units, int $from, int $to): array
    {
        $start = max(0, $from - self::CONTEXT_UTF16_LEN);
        $end = min(count($units), $to + self::CONTEXT_UTF16_LEN);
        if (self::insidePair($units, $start)) {
            $start++;
        }
        if (self::insidePair($units, $end)) {
            $end--;
        }

        return [
            mb_convert_encoding(implode('', array_slice($units, $start, $from - $start)), 'UTF-8', 'UTF-16BE'),
            mb_convert_encoding(implode('', array_slice($units, $to, $end - $to)), 'UTF-8', 'UTF-16BE'),
        ];
    }

    private function remapToOffset(CommentAnchorData $anchor, string $text, int $from, int $quoteLen): SnapshotResolutionResult
    {
        $to = $from + $quoteLen;
        [$prefix, $suffix] = self::context($this->toUtf16Units($text), $from, $to);

        $payload = [
            'schema' => 1,
            'block_id' => $anchor->blockId,
            'from_utf16' => $from,
            'to_utf16' => $to,
            'prefix' => $prefix,
            'suffix' => $suffix,
        ];

        return new SnapshotResolutionResult(
            state: AnchorState::Attached,
            selectorPayload: $payload,
            quoteText: $anchor->quoteText,
            changed: $payload !== $anchor->selectorPayload,
        );
    }

    private static function resolvable(CommentAnchorData $anchor): bool
    {
        return $anchor->selectorKind === SelectorKind::SnapshotUtf16 && $anchor->anchorState === AnchorState::Attached;
    }

    private static function unchanged(CommentAnchorData $anchor): SnapshotResolutionResult
    {
        return new SnapshotResolutionResult($anchor->anchorState, $anchor->selectorPayload, $anchor->quoteText, false);
    }

    private function detach(CommentAnchorData $anchor): SnapshotResolutionResult
    {
        return new SnapshotResolutionResult(
            state: AnchorState::Detached,
            selectorPayload: $anchor->selectorPayload,
            quoteText: $anchor->quoteText,
            changed: $anchor->anchorState !== AnchorState::Detached,
        );
    }
}
