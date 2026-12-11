<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Packman\Attributes\Internal;

/** Request validator for `POST documents/{node}/releases/{release}/revoke`. */
#[Internal]
final class RevokeReleaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'reason' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function reason(): ?string
    {
        $raw = $this->input('reason');

        return is_string($raw) && trim($raw) !== '' ? trim($raw) : null;
    }
}
