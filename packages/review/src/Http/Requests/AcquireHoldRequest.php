<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Http\Requests;

use DateTimeImmutable;
use Illuminate\Validation\Rule;
use Packman\Attributes\Internal;
use Vaulter\EditorPro\Review\Data\AcquireHoldInput;
use Vaulter\EditorPro\Review\Enums\HoldReason;
use Vaulter\Http\Requests\VaulterFormRequest;

/** Request payload for `POST review/documents/{node}/revisions/{revision}/holds`. */
#[Internal]
final class AcquireHoldRequest extends VaulterFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'hold_reason' => ['required', 'string', Rule::in(array_map(static fn (HoldReason $r): string => $r->value, HoldReason::cases()))],
            'owner_type' => ['required', 'string', 'max:64'],
            'owner_ref' => ['required', 'string', 'max:191'],
            'expires_at' => ['nullable', 'date'],
            'content_sha256' => ['nullable', 'string', 'size:64', 'regex:/^[0-9a-f]{64}$/'],
        ];
    }

    public function toData(): AcquireHoldInput
    {
        $rawExpires = $this->input('expires_at');
        $rawSha = $this->input('content_sha256');
        $rawReason = $this->input('hold_reason');
        $rawOwnerType = $this->input('owner_type');
        $rawOwnerRef = $this->input('owner_ref');

        return new AcquireHoldInput(
            reason: HoldReason::from(is_string($rawReason) ? $rawReason : ''),
            ownerType: is_string($rawOwnerType) ? $rawOwnerType : '',
            ownerRef: is_string($rawOwnerRef) ? $rawOwnerRef : '',
            expiresAt: is_string($rawExpires) && $rawExpires !== '' ? new DateTimeImmutable($rawExpires) : null,
            contentSha256: is_string($rawSha) && $rawSha !== '' ? $rawSha : null,
        );
    }
}
