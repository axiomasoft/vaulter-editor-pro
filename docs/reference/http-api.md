# HTTP API

All routes are registered in the Vaulter API group: the prefix is
`vaulter.routes` `versionedPrefix()` (`api/vaulter/v1` by default), the middleware is the
Vaulter authenticated stack, and route names start with `vaulter.v1.`. Path parameters match
`[A-Za-z0-9_-]+`. Routes marked **idempotent** run behind the Vaulter `vaulter.idempotency`
middleware: an `Idempotency-Key` header makes a retry replay the first answer. Errors are
[problem documents](errors.md).

## Review

See [Workflows assignments and conflicting decisions](../guides/workflow-approvals.md).

| Method | Path | Name | Idempotent | Purpose |
| --- | --- | --- | --- | --- |
| GET | `review/documents/{node}/pins` | `review.pins.index` | | List revision pins |
| POST | `review/documents/{node}/revisions/{revision}/pin` | `review.pins.store` | yes | Pin a revision (`pin_reason`, `expires_at`) |
| DELETE | `review/documents/{node}/revisions/{revision}/pin` | `review.pins.destroy` | yes | Unpin |
| GET | `review/documents/{node}/holds` | `review.holds.index` | | List multi-reason retention holds (`include_released`, `include_expired`) |
| POST | `review/documents/{node}/revisions/{revision}/holds` | `review.holds.store` | yes | Acquire a named retention hold (`hold_reason`, `owner_type`, `owner_ref`, `expires_at`) |
| DELETE | `review/documents/{node}/holds/{hold}` | `review.holds.destroy` | yes | Release a retention hold (`release_retention`) |
| GET | `review/documents/{node}/approvals` | `review.approvals.index` | | List revision approval bindings with companion source digests |
| POST | `review/documents/{node}/revisions/{revision}/approvals` | `review.approvals.store` | yes | Bind an assignment and freeze sources. Optional `retain_until` limits [retention](../guides/workflow-approvals.md#retention) independently of `due_at`. |
| POST | `review/documents/{node}/approvals/{approval}/outcome` | `review.approvals.outcome` | yes | Record a monotonic approval state transition or reassignment |
| GET | `review/documents/{node}/revisions/{revision}/preview` | `review.revisions.preview` | | Read-only content of a revision |
| GET | `review/documents/{node}/compare?from=&to=` | `review.revisions.compare` | | Compare two revisions; `to` omitted or `working` means the working document |
| GET | `review/nodes/{node}/comments?status=` | `review.comments.index` | | List comments; `status` is `all` (default), `active`, `resolved`, `detached` or `archived` |
| POST | `review/nodes/{node}/comments` | `review.comments.store` | yes | Add a comment, optionally anchored (`snapshot_utf16` or `yjs_relative` selector) or as a reply (`parent_id`) |
| POST | `review/nodes/{node}/comments/{comment}/resolve` | `review.comments.resolve` | yes | Resolve (`If-Match`) |
| POST | `review/nodes/{node}/comments/{comment}/reopen` | `review.comments.reopen` | yes | Reopen (`If-Match`) |
| POST | `review/nodes/{node}/comments/{comment}/reanchor` | `review.comments.reanchor` | yes | Move the anchor to a new range (`If-Match`) |
| PATCH | `review/nodes/{node}/comments/{comment}` | `review.comments.update` | yes | Edit the body, author only (`If-Match`) |
| POST | `review/nodes/{node}/comments/{comment}/archive` | `review.comments.archive` | yes | Archive (`If-Match`) |
| DELETE | `review/nodes/{node}/comments/{comment}` | `review.comments.destroy` | yes | Delete (`If-Match`) |
| GET | `review/documents/{node}/suggestions/capabilities` | `review.suggestions.capabilities` | | Suggestion kinds and structures the server accepts |
| GET | `review/documents/{node}/suggestions` | `review.suggestions.index` | | List suggestions |
| POST | `review/documents/{node}/suggestions` | `review.suggestions.store` | yes | Save a text or structural suggestion |
| POST | `review/documents/{node}/suggestions/{suggestion}/accept` | `review.suggestions.accept` | yes | Accept one suggestion |
| POST | `review/documents/{node}/suggestions/{suggestion}/reject` | `review.suggestions.reject` | yes | Reject one suggestion |
| POST | `review/documents/{node}/suggestions/groups/{group}/accept` | `review.suggestions.groups.accept` | yes | Accept a group (for example a replacement) |
| POST | `review/documents/{node}/suggestions/groups/{group}/reject` | `review.suggestions.groups.reject` | yes | Reject a group |
| POST | `review/documents/{node}/suggestions/bulk/accept` | `review.suggestions.bulk.accept` | yes | Accept many |
| POST | `review/documents/{node}/suggestions/bulk/reject` | `review.suggestions.bulk.reject` | yes | Reject many |

Accept and reject take `generation` (the document generation the decision was made on),
`expected_version` (one suggestion) or `expected_versions` (a group, keyed by suggestion id)
and an optional `command_id`. Bulk decisions take `generation`, `scope` (`all`; `by_user` with
`author_subject`; `in_range` with `from` and `to`) and an optional `command_id`.

Suggestion kinds: `insert`, `delete`, `replace`, `mark_change`, `attr_change`, `block_split`,
`block_join`, `list_change`, `table_change`.

Pass `per_page` (1–200, default 50) or `cursor` to page suggestions and revision pins.
The response contains `data` and `meta: {per_page, next_cursor}`. A null cursor marks the last page.
Paged suggestions use ascending suggestion ID. Supplying `open_only` also selects the paged response. Set it to `true` or `1` to filter open changes. Use `false` or `0` to include decided changes. Paged pins use ascending
revision ID and honor `include_expired`. Existing list requests retain their response and ordering.
A document generation accepts up to 1000 open suggestions. Saving another returns HTTP 422
with code `unsupported_suggestion` and `meta.reason` set to `open_suggestion_limit`. Existing drafts can still be amended.


## Exchange

| Method | Path | Name | Idempotent | Purpose |
| --- | --- | --- | --- | --- |
| POST | `documents/{node}/exchange-jobs` | `exchange.jobs.store` | yes | Register an import or export job; `202` while queued or running, `200` for an existing finished job |
| GET | `documents/{node}/exchange-jobs/{job}?include_preview=` | `exchange.jobs.show` | | Job state, diagnostics and (import) preview; `include_preview` defaults to true |
| GET | `documents/{node}/exchange-jobs/{job}/file` | `exchange.jobs.file` | | Download the exported DOCX (`ETag` is its SHA-256) |
| POST | `documents/{node}/exchange-jobs/{job}/apply` | `exchange.jobs.apply` | yes | Apply an import preview; `200`, or `202` while the write is pending |
| GET | `documents/{node}/releases` | `exchange.releases.index` | | List immutable document releases (`include_revoked`, `include_expired`) |
| POST | `documents/{node}/releases` | `exchange.releases.store` | yes | Create an immutable release artifact with frozen embedded source snapshots |
| GET | `documents/{node}/releases/{release}` | `exchange.releases.show` | | Show release metadata and frozen source snapshots |
| GET | `documents/{node}/releases/{release}/file` | `exchange.releases.file` | | Multi-user release download (`ETag` SHA-256) with live source ACL verification |
| POST | `documents/{node}/releases/{release}/revoke` | `exchange.releases.revoke` | yes | Revoke an immutable release (`reason`) |

For an approved release send `revision_id`, `approval_id`, `format` and an
`Idempotency-Key`. A named delivery also takes `recipient_subject` and a future
`expires_at` with a timezone. Build the subject from the receiving actor's
`ref()` as `$ref->type.':'.$ref->id`. The creating editor needs Download.
Named and approved releases require an explicit revision and empty options.
They exclude live sections and discussions belonging to a later draft.
An omitted subject retains the ordinary document and source ACLs. A named
release additionally requires the exact recipient for list, show and download.
The restriction covers the release endpoints. A grant to read the live document
also allows the recipient to read later drafts via Documents. For an audience
that must never see draft B, keep drafts in a separate restricted document.
Grant access to the published document and its sources separately. Set
`VaulterReleaseList`'s `canRevoke` to false for read-only recipients.

A release records `docx_sha256` for the conversion input and `artifact_sha256`
for the delivered file. PDF releases also record `converter_version` and
`template_version`. Older rows can have null values. Preserve the release ID
returned to the issuing editor for later revocation. A new revision needs its
own delivery. Wrong recipients and expired named deliveries return 404.
A revoked release stops serving bytes, including to the original recipient.

Register body: `kind` (`import` or `export`, required), `format` (`docx` or `pdf`), `profile_id`,
`request_key`, and for an import the source as a multipart `file`, `docx_b64` or
`source_blob_id`. `request_key` identifies the job; when it is omitted the `Idempotency-Key`
header is used, and a request without either is refused. Reusing a key with different
parameters answers `exchange_idempotency_conflict`. Apply body: `apply_command_id`
and optionally `expected_generation` / `expected_position`. A DOCX import that would exceed 1000 open suggestions returns HTTP 422 with code `exchange_invalid_command` and `meta.reason` set to `open_suggestion_limit`. Pending journal imports reserve their slots until rejection or materialization.

Job states: `queued` → `running` → `preview_ready` (import) or `completed` (export) →
`applied` (import, after apply); any of them may end in `failed` with `error_code` and
`diagnostics_report`.

## Reattaching comments

A deleted or ambiguous quote stays visible as detached in the authorized thread.
Use the `requestReanchor` event from `VaulterRangeComments` to remember the chosen
thread and its anchor ETag. Clear any old selection. Ask the author to select a new
range, preview the quote, then call `reanchor(comment.id, selection, comment.anchor.etag)`
on confirmation. For snapshots select one text block using `extractSnapshotSelectionRange`.
A hard break counts as one UTF-16 unit. An emoji may occupy several units.
A stale range or tag returns 412. Reload the comment and let the author select again.
The outbox records `review.comment.reanchored` with the block and anchor version.
No quote or comment text is included. For live Yjs comments supply the current
`doc`, `ydoc`, `fragment` and binding `mapping` in the actuality context.
Decide a pending insertion before splitting inside it. The editor reports
`split_inside_pending_insert` through the unsupported edit callback.
