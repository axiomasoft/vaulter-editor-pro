<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Support;

use Packman\Attributes\Internal;
use Vaulter\EditorPro\Review\Contracts\MirrorPhase;
use Vaulter\EditorPro\Review\Contracts\OfficeMirrorState;

/** A closed set of public decision facts. Never copy a provider payload, prompt or chat transcript. */
#[Internal]
final class OfficeEvidence
{
    /** @return array<string, string|int> */
    public static function fromEvent(OfficeMirrorState $event): array
    {
        return self::read([
            'initiator_subject' => $event->initiatorSubject,
            'reviewer_subject' => $event->decidedBySubject,
            'executor_subject' => $event->phase === MirrorPhase::Committed ? $event->executorSubject : null,
            'decision_id' => $event->decisionId,
            'command_id' => $event->commandId,
            'source_version' => $event->sourceVersion,
            'plan_digest' => $event->planDigest,
        ]);
    }

    /** @return array<string, string|int> */
    public static function read(mixed $value): array
    {
        if (! is_array($value) || ! is_int($value['source_version'] ?? null)
            || ! is_string($value['plan_digest'] ?? null) || preg_match('/\A[0-9a-f]{64}\z/', $value['plan_digest']) !== 1) {
            return [];
        }
        $result = ['source_version' => $value['source_version'], 'plan_digest' => $value['plan_digest']];
        foreach (['initiator_subject', 'reviewer_subject', 'executor_subject', 'decision_id', 'command_id'] as $key) {
            if (is_string($value[$key] ?? null) && self::validIdentifier($value[$key])) {
                $result[$key] = $value[$key];
            }
        }

        return $result;
    }

    public static function validIdentifier(string $value): bool
    {
        return trim($value) !== '' && strlen($value) <= 255 && preg_match('/[\x00-\x1f\x7f]/u', $value) === 0;
    }
}
