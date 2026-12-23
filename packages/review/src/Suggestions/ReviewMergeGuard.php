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

        $localById = [];
        foreach ($local['blocks'] ?? [] as $b) {
            if (isset($b['id']) && is_string($b['id'])) {
                $localById[$b['id']] = (string) ($b['text'] ?? '');
            }
        }
        $baseById = [];
        foreach ($base['blocks'] ?? [] as $b) {
            if (isset($b['id']) && is_string($b['id'])) {
                $baseById[$b['id']] = (string) ($b['text'] ?? '');
            }
        }

        foreach ($suggestions as $sug) {
            [$sugId, $blockId, $start, $end] = $sug;
            $blockId = (string) $blockId;
            if (!isset($localById[$blockId])) {
                return [
                    'ok' => false,
                    'reason' => 'review_overlap',
                    'conflicts' => [['code' => 'review_overlap', 'blockId' => $blockId, 'suggestionId' => $sugId]],
                ];
            }
            $baseText = $baseById[$blockId] ?? '';
            $localText = $localById[$blockId];
            if ($baseText !== $localText && $this->editOverlapsRange($baseText, $localText, (int) $start, (int) $end)) {
                return [
                    'ok' => false,
                    'reason' => 'review_overlap',
                    'conflicts' => [['code' => 'review_overlap', 'blockId' => $blockId, 'suggestionId' => $sugId]],
                ];
            }
        }

        return ['ok' => true];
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
