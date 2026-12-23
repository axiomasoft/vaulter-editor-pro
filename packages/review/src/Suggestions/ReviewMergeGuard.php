<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Suggestions;

use Vaulter\Documents\Merge\ReviewMergeGuard as ReviewMergeGuardContract;

/**
 * Evaluates whether a proposed three-way document merge overlaps any active review suggestions.
 */
final class ReviewMergeGuard implements ReviewMergeGuardContract
{
    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $local
     * @param  array<string, mixed>  $remote
     * @param  array<string, mixed>  $candidate
     * @return array{ok: bool, reason?: string, conflicts?: list<array<string, mixed>>}
     */
    public function evaluate(array $base, array $local, array $remote, array $candidate): array
    {
        $suggestions = $remote['suggestions'] ?? [];
        if ($suggestions === []) {
            return ['ok' => true];
        }

        $localById = $this->blockTexts($local['blocks'] ?? []);
        $baseById = $this->blockTexts($base['blocks'] ?? []);
        if (! is_array($suggestions) || $localById === null || $baseById === null) {
            return ['ok' => false, 'reason' => 'review_overlap'];
        }

        foreach ($suggestions as $sug) {
            if (! is_array($sug) || ! is_string($sug[0] ?? null) || ! is_string($sug[1] ?? null)
                || ! is_int($sug[2] ?? null) || ! is_int($sug[3] ?? null) || $sug[2] < 0 || $sug[3] < $sug[2]) {
                return ['ok' => false, 'reason' => 'review_overlap'];
            }
            [$sugId, $blockId, $start, $end] = $sug;
            if (! isset($localById[$blockId])) {
                return [
                    'ok' => false,
                    'reason' => 'review_overlap',
                    'conflicts' => [['code' => 'review_overlap', 'blockId' => $blockId, 'suggestionId' => $sugId]],
                ];
            }
            $baseText = $baseById[$blockId] ?? '';
            $localText = $localById[$blockId];
            if ($baseText !== $localText && $this->editOverlapsRange($baseText, $localText, $start, $end)) {
                return [
                    'ok' => false,
                    'reason' => 'review_overlap',
                    'conflicts' => [['code' => 'review_overlap', 'blockId' => $blockId, 'suggestionId' => $sugId]],
                ];
            }
        }

        return ['ok' => true];
    }

    /** @return array<string, string>|null */
    private function blockTexts(mixed $blocks): ?array
    {
        if (! is_array($blocks)) {
            return null;
        }
        $byId = [];
        foreach ($blocks as $block) {
            if (! is_array($block) || ! is_string($block['id'] ?? null) || isset($byId[$block['id']])
                || ! is_string($block['text'] ?? '')) {
                return null;
            }
            $byId[$block['id']] = $block['text'] ?? '';
        }

        return $byId;
    }

    private function editOverlapsRange(string $base, string $target, int $start, int $end): bool
    {
        $bLen = mb_strlen($base, 'UTF-8');
        $tLen = mb_strlen($target, 'UTF-8');
        $prefix = 0;
        $maxPrefix = min($bLen, $tLen);
        while ($prefix < $maxPrefix && mb_substr($base, $prefix, 1, 'UTF-8') === mb_substr($target, $prefix, 1, 'UTF-8')) {
            $prefix++;
        }
        $suffix = 0;
        $maxSuffix = min($bLen - $prefix, $tLen - $prefix);
        while ($suffix < $maxSuffix && mb_substr($base, $bLen - 1 - $suffix, 1, 'UTF-8') === mb_substr($target, $tLen - 1 - $suffix, 1, 'UTF-8')) {
            $suffix++;
        }
        $editEnd = $bLen - $suffix;
        if ($prefix === $editEnd) {
            return $prefix > $start && $prefix < $end;
        }

        return $prefix < $end && $start < $editEnd;
    }
}
