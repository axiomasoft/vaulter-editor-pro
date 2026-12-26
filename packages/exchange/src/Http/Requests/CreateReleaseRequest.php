<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Http\Requests;

use DateTimeImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Packman\Attributes\Internal;
use Vaulter\EditorPro\Exchange\Data\CreateReleaseInput;
use Vaulter\EditorPro\Exchange\Enums\ExchangeFormat;
use Vaulter\EditorPro\Exchange\Runtime\ReleaseArtifactRendererRegistry;

/** Request validator for `POST documents/{node}/releases`. */
#[Internal]
final class CreateReleaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $formats = array_map(static fn (ExchangeFormat $f): string => $f->value, ExchangeFormat::cases());
        if ($this->container->bound(ReleaseArtifactRendererRegistry::class)) {
            foreach ($this->container->make(ReleaseArtifactRendererRegistry::class)->formats() as $format) {
                if (! in_array($format, $formats, true)) {
                    $formats[] = $format;
                }
            }
        }

        return [
            'revision_id' => ['nullable', 'string', 'max:64'],
            'format' => ['sometimes', 'string', Rule::in($formats)],
            'profile_id' => ['nullable', 'string', 'max:64'],
            'profile' => ['nullable', 'string', 'max:64'],
            'title' => ['nullable', 'string', 'max:255'],
            'approval_id' => ['nullable', 'uuid'],
            'expires_at' => ['nullable', 'date'],
            'recipient_subject' => ['sometimes', 'required', 'string', 'max:255'],
            'options' => ['sometimes', 'array'],
        ];
    }

    public function revisionId(): ?string
    {
        $raw = $this->input('revision_id');

        return is_string($raw) && trim($raw) !== '' ? trim($raw) : null;
    }

    public function toData(): CreateReleaseInput
    {
        $rawFormat = $this->input('format');
        $normalizedFormat = is_string($rawFormat) && trim($rawFormat) !== ''
            ? strtolower(trim($rawFormat))
            : ExchangeFormat::Docx->value;
        $format = ExchangeFormat::tryFrom($normalizedFormat) ?? $normalizedFormat;

        $profile = $this->input('profile_id') ?? $this->input('profile');
        $rawTitle = $this->input('title');
        $rawApproval = $this->input('approval_id');
        $rawExpires = $this->input('expires_at');
        $recipient = $this->input('recipient_subject');
        $rawOpts = $this->input('options', []);
        $options = [];
        if (is_array($rawOpts)) {
            foreach ($rawOpts as $k => $v) {
                $options[(string) $k] = $v;
            }
        }

        return new CreateReleaseInput(
            format: $format,
            profileId: is_string($profile) && trim($profile) !== '' ? trim($profile) : null,
            title: is_string($rawTitle) && trim($rawTitle) !== '' ? trim($rawTitle) : null,
            approvalId: is_string($rawApproval) && trim($rawApproval) !== '' ? trim($rawApproval) : null,
            expiresAt: is_string($rawExpires) && trim($rawExpires) !== '' ? new DateTimeImmutable($rawExpires) : null,
            options: $options,
            recipientSubject: is_string($recipient) ? $recipient : null,
        );
    }
}
