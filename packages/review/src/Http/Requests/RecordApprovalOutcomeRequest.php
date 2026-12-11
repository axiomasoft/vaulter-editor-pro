<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Http\Requests;

use Illuminate\Validation\Rule;
use Packman\Attributes\Internal;
use Vaulter\EditorPro\Review\Data\RecordApprovalOutcomeInput;
use Vaulter\EditorPro\Review\Enums\ApprovalState;
use Vaulter\Http\Requests\VaulterFormRequest;

/** Request payload for `POST review/documents/{node}/approvals/{approval}/outcome`. */
#[Internal]
final class RecordApprovalOutcomeRequest extends VaulterFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'state' => ['required', 'string', Rule::in(array_map(static fn (ApprovalState $s): string => $s->value, ApprovalState::cases()))],
            'source_version' => ['required', 'integer', 'min:1'],
            'event_hash' => ['required', 'string', 'size:64', 'regex:/^[0-9a-f]{64}$/'],
            'assignee_subject' => ['nullable', 'string', 'max:255'],
            'decision_note' => ['nullable', 'string', 'max:4000'],
        ];
    }

    public function toData(): RecordApprovalOutcomeInput
    {
        $rawState = $this->input('state');
        $rawHash = $this->input('event_hash');
        $rawAssignee = $this->input('assignee_subject');
        $rawNote = $this->input('decision_note');

        return new RecordApprovalOutcomeInput(
            state: ApprovalState::from(is_string($rawState) ? $rawState : ''),
            sourceVersion: $this->integer('source_version'),
            eventHash: is_string($rawHash) ? $rawHash : '',
            assigneeSubject: is_string($rawAssignee) && $rawAssignee !== '' ? $rawAssignee : null,
            decisionNote: is_string($rawNote) && $rawNote !== '' ? $rawNote : null,
        );
    }
}
