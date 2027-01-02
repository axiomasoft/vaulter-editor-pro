# Agent Guide — Vaulter Editor Pro

Lean map for developing `axiomasoft/vaulter-editor-pro`.

## Package Map

| Package | Namespace / npm | Responsibility |
| --- | --- | --- |
| `packages/contracts` | `Vaulter\EditorPro\Contracts\` | Pure `#[Api]`/`#[Spi]` interfaces and DTOs shared between `review`, `exchange`, and host apps. |
| `packages/review` | `Vaulter\EditorPro\Review\` | Anchored comments, suggestions, revision pins/holds/approvals, and `Review\Contracts\*` mirror ports. |
| `packages/exchange` | `Vaulter\EditorPro\Exchange\` | DOCX import/export jobs, document releases, ZIP guards, and Node CLI bridge. |
| `packages/docx` | `@vaulter/editor-pro-docx` | Node 26 DOCX ↔ TipTap CLI (`dist/cli.js` built by `composer docx:cli`). |
| `packages/vue` | `@vaulter/editor-pro-vue` | Vue 3 editor components. |

## Shared Per-Package Support (No Cross-Package `#[Internal]`)

- Review: `Review\Support\{ReceiptFields, Payload, ReviewDriveHandle, ContentProtectionGuard}`, `Review\Enums\CommentMutationVerb`.
- Exchange: `Exchange\Support\{ReceiptFields, Payload, ContentProtectionGuard}`, `Exchange\Http\Support\ExchangeDriveHandle`.
- Always check `BoundaryAndPolicyTest`, `ExchangeBoundaryAndPolicyTest`, and `ContractsBoundaryTest` after adding or moving types.

## Key Ecosystem Seam

- `vaulter-ai/packages/documents` imports `Vaulter\EditorPro\Review\Contracts\{ProposalVisibilityPolicy, ProposalMirrorPort, LegacyAttachResult, MirrorPhase, MirrorResult, MirrorTextTarget, OfficeMirrorState, LegacyMirrorKey, LegacyMirrorPage}` and reflects on `SuggestionOperations` / `TextSuggestionInput`. Do not break or move them.

## Verification Matrix

| Change scope | Required checks |
| --- | --- |
| PHP (`contracts`/`review`/`exchange`) | `composer validate --strict` (root + touched package), `engineering-rails.py --root .`, Pint, PHPStan, Rector `--dry-run`, Pest |
| `packages/docx` | `npm --workspace @vaulter/editor-pro-docx run test`, `typecheck`, `build` |
| `packages/vue` | `npm --workspace @vaulter/editor-pro-vue run test`, `typecheck`, `build` |
| Problem codes / errors | `composer docs:errors` |
