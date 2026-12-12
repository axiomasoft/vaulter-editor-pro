<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Http\Requests;

use DateTimeImmutable;
use Packman\Attributes\Internal;
use Vaulter\EditorPro\Review\Data\ApprovalSourceInput;
use Vaulter\EditorPro\Review\Data\BindRevisionApprovalInput;
use Vaulter\Http\Requests\VaulterFormRequest;

/** Request payload for `POST review/documents/{node}/revisions/{revision}/approvals`. */
#[Internal]
final class BindApprovalRequest extends VaulterFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'external_system' => ['required', 'string', 'max:64'],
            'external_assignment_id' => ['required', 'string', 'max:191'],
            'assignee_subject' => ['required', 'string', 'max:255'],
            'anchor_block_id' => ['nullable', 'string', 'max:255'],
            'anchor_comment_id' => ['nullable', 'string', 'max:64'],
            'due_at' => ['nullable', 'date'],
            'retain_until' => ['nullable', 'date'],
            'source_version' => ['sometimes', 'integer', 'min:1'],
            'sources' => ['sometimes', 'array', 'max:64'],
            'sources.*.source_kind' => ['required', 'string', 'max:48'],
            'sources.*.source_node_id' => ['required', 'string', 'max:64'],
            'sources.*.source_revision_id' => ['nullable', 'string', 'max:64'],
            'sources.*.source_selector' => ['required', 'array'],
            'sources.*.resolved_value' => ['required', 'array'],
            'sources.*.value_sha256' => ['required', 'string', 'size:64', 'regex:/^[0-9a-f]{64}$/'],
        ];
    }

    public function toData(): BindRevisionApprovalInput
    {
        $rawDue = $this->input('due_at');
        $rawRetention = $this->input('retain_until');
        $rawBlock = $this->input('anchor_block_id');
        $rawComment = $this->input('anchor_comment_id');
        $rawVersion = $this->input('source_version', 1);
        $rawSources = $this->input('sources', []);

        $sources = [];
        if (is_array($rawSources)) {
            foreach ($rawSources as $src) {
                if (! is_array($src)) {
                    continue;
                }
                /** @var array<string, mixed> $selector */
                $selector = is_array($src['source_selector'] ?? null) ? $src['source_selector'] : [];
                /** @var array<string, mixed> $resolved */
                $resolved = is_array($src['resolved_value'] ?? null) ? $src['resolved_value'] : [];
                $sources[] = new ApprovalSourceInput(
                    sourceKind: is_string($src['source_kind'] ?? null) ? $src['source_kind'] : '',
                    sourceNodeId: is_string($src['source_node_id'] ?? null) ? $src['source_node_id'] : '',
                    sourceRevisionId: is_string($src['source_revision_id'] ?? null) ? $src['source_revision_id'] : null,
                    sourceSelector: $selector,
                    resolvedValue: $resolved,
                    valueSha256: is_string($src['value_sha256'] ?? null) ? $src['value_sha256'] : '',
                );
            }
        }

        $rawExternalSystem = $this->input('external_system');
        $rawExternalAssignmentId = $this->input('external_assignment_id');
        $rawAssigneeSubject = $this->input('assignee_subject');

        return new BindRevisionApprovalInput(
            externalSystem: is_string($rawExternalSystem) ? $rawExternalSystem : '',
            externalAssignmentId: is_string($rawExternalAssignmentId) ? $rawExternalAssignmentId : '',
            assigneeSubject: is_string($rawAssigneeSubject) ? $rawAssigneeSubject : '',
            anchorBlockId: is_string($rawBlock) && $rawBlock !== '' ? $rawBlock : null,
            anchorCommentId: is_string($rawComment) && $rawComment !== '' ? $rawComment : null,
            dueAt: is_string($rawDue) && $rawDue !== '' ? new DateTimeImmutable($rawDue) : null,
            sourceVersion: is_numeric($rawVersion) ? (int) $rawVersion : 1,
            sources: $sources,
            retainUntil: is_string($rawRetention) && $rawRetention !== '' ? new DateTimeImmutable($rawRetention) : null,
        );
    }
}
