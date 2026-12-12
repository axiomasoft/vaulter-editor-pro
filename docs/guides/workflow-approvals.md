# Bind a Workflows assignment to a revision

In the pilot, the host's Workflows service authorizes the reviewer, owns the deadline
and serializes votes. Review stores the projection of that decision and holds the
assigned revision. The host must authorize the current tenant, assignment, actor,
document and each companion source before accepting a vote. Recheck the revision
and source manifest against the assignment. A revision hold grants no read rights.

## Keep one decision owner

For a server-only bridge, block all three direct approval routes in the browser,
including the list. Review checks document access and the list includes each
source selector and resolved value. That information can require additional
permissions. Register the following in the host after the Review routes are
registered and before caching routes. Rebuild the route cache and restart workers.

```php
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

Gate::define('use-direct-approval-routes', static fn (): bool => false);
foreach (['index', 'store', 'outcome'] as $action) {
    Route::getRoutes()->getByName('vaulter.v1.review.approvals.'.$action)
        ->middleware(Authorize::using('use-direct-approval-routes'));
}
```

Use the host's authenticated endpoint to display an assignment. Load it in
the current tenant and check the current principal's right to see that assignment.
Resolve the binding with `findByExternal` on the viewer's drive. Authorize the
exact document revision and each pinned source through its owner every time,
including after a conflict. For a document source use `content($node, $revisionId)`
on the viewer's Documents handle. For a workbook use the workbook owner's
authorized reader. Omit the card if the revision, source or policy is unavailable.
Return only the fields needed by the view. A separate audience decision is
required for detached copies.

The host receives votes on its own endpoint. It records the winner once against
the expected assignment version. Deliver committed events from that transaction
through a trusted worker. Resolve the appropriate acting drive for each delivery.
The port still requires edit access and applies the configured content policy.
Keep the human voter in the Workflows audit trail if the delivery actor is a service.

| Identity | Scope |
| --- | --- |
| Tenant, external system and assignment ID | Stable identity of the assignment across a delegation |
| Review approval ID | Binding returned by Review, scoped to this document |
| Revision ID and snapshot digest | Immutable decision basis including companion source selectors and value digests |
| Source version and event hash | Monotonic Workflows version and SHA-256 of the immutable event bytes |
| Delivery ID and HTTP idempotency key | Transport attempts for one event. Preserve the original key on HTTP retries |

## Project committed events

Use the scoped `RevisionApprovalPort` returned by `ReviewManager::approvals`.
Here `$sources` contains authorized `ApprovalSourceInput` objects. For a cell,
supply its workbook node and revision, selector, resolved value and value digest.
Persist the returned approval ID and snapshot digest alongside the assignment.

```php
use Vaulter\EditorPro\Review\Data\BindRevisionApprovalInput;
use Vaulter\EditorPro\Review\Data\RecordApprovalOutcomeInput;
use Vaulter\EditorPro\Review\Enums\ApprovalState;
use Vaulter\EditorPro\Review\ReviewManager;

$port = app(ReviewManager::class)->approvals($drive);
$bound = $port->bind($node, $revision, new BindRevisionApprovalInput(
    externalSystem: 'workflows',
    externalAssignmentId: 'task-22',
    assigneeSubject: 'user:1',
    sources: $sources,
));
$port->recordOutcome($node, $bound->id, new RecordApprovalOutcomeInput(
    state: ApprovalState::Pending,
    sourceVersion: 2,
    eventHash: hash('sha256', $delegationBytes),
    assigneeSubject: 'user:8',
));
$port->recordOutcome($node, $bound->id, new RecordApprovalOutcomeInput(
    state: ApprovalState::Cancelled,
    sourceVersion: 3,
    eventHash: hash('sha256', $withdrawalBytes),
));
$current = $port->findByExternal($node, 'workflows', 'task-22');
```

The last step could instead project `Approved` or `Rejected`. All three terminal
states close the assignment. A late event from the previous reviewer receives
`revision_approval_conflict`. Reconcile with Workflows and read the binding again.
Reusing a version and hash with a different state, note or explicit assignee also
conflicts. An identical outcome delivered again returns the recorded state and
creates no additional `review.approval.decided` event. Previously emitted duplicates
can still arrive. Consumers should deduplicate by approval ID and source version.

For direct PHP calls with `withIdempotencyKey`, Review now includes the source
selector in the default binding fingerprint. Two cells with equal values are
distinct sources. A retry of an older keyed binding with sources may yield
`idempotency_key_reused`. Check the immutable binding and snapshot digest before
issuing a new delivery. If your adapter supplies its own fingerprint, cover the
entire immutable request including selectors. HTTP uses its transport fingerprint.

## Refresh a second window

The Vue helper accepts an adapter with `recordOutcome` and `list`. In the pilot
send the vote to Workflows and read the authorized current assignment from its
endpoint. The browser sends the assignment ID, vote and delivery key. The server
owns the event hash and source version. Translate a stale-decision response
(such as `approval_slot_escalated`) to a `ReviewApiError` with HTTP 409 and code
`revision_approval_conflict`. Do the fresh read at the owner even when the
projection worker is still catching up. For deployments where Review owns
the decision directly, pass `client.approvals` from `createReviewClient`.

```ts
import { recordApprovalOutcome } from '@vaulter/editor-pro-vue'

const vote = { state: 'approved' } as const
const result = await recordApprovalOutcome(adapter, nodeId, approvalId, vote, deliveryKey)
if (result.kind === 'conflict') {
  approvals.value = approvals.value.filter(item => item.id !== approvalId)
  if (result.approval) approvals.value.push(result.approval)
  approvalConflictId.value = result.approval?.id ?? null
}
```

Pass the updated list and `approvalConflictId` to `VaulterHistoryCompare`.
The status on the matching badge explains the conflict. Clear the ID after
acknowledgement or navigation. Override the `approvalConflict` slot for localized
copy, for example «Поручение изменилось. Ваше решение не применено. Показан
текущий статус». A missing row removes the old card. If access ends, clear the
view and derived data. Propagate other errors and reconcile an unknown outcome
by the original intent. The helper never resubmits the decision. A successful
receipt describes that delivery and can precede a later change.

Existing `recordOutcome` calls continue to throw on conflicts. The client can read
the legacy `expired` label. Use `cancelled` when withdrawing a Review assignment.
No database migration is needed. To roll back, pause new deliveries, reconcile
outstanding versions and keep the host write restriction while reverting clients.

The executable examples are in `packages/review/tests/Feature/WorkflowApprovalTest.php`
and `RevisionApprovalTest.php`. Run `RevisionApprovalRaceTest.php` on an isolated
PostgreSQL test database with pcntl and posix. The two processes use separate
connections. One test races deliveries at Review. The second uses a single-tenant
host fixture with an atomic version check. Both windows read the owner's decision
before a worker delivers it twice to Review. The result is one projection event.
The fixture exercises the integration contract. Qualify the actual Workflows
service and its policy separately in the host environment.

## Open an assignment from the inbox

The [inbox example](../../tests/e2e/frontend/ReviewInbox.vue) opens a notification
by opaque assignment ID. The [test host](../../tests/e2e/php/ReviewInbox.php)
owns the assignment in PostgreSQL. Only the authenticated assignee may open
or approve it. Resolve the notification through this endpoint each time.
Keep the document ID, any source selectors and all text out of notifications.

1. Look up a pending task in the actor's current tenant. Use the actor's
   drive to resolve the binding. Check the revision, snapshot digest,
   reviewer and version against the owner. Hide the task when the projection
   lags. This example only handles a document with no companion sources.
   Reject unsupported sources until their own readers can authorize them.
2. Call `$review->pins($viewer)->compare($node, $assignedRevision)`.
   The first document is the assigned checkpoint. The second is the working
   draft. In this example both have the same document read policy. If the
   actor may only see the first, use `preview($node, $assignedRevision)`
   and omit the draft. The hold on this checkpoint comes from the approval
   binding. Opening the comparison requires no new pin or write.
3. Render the checkpoint and the draft in separate read-only panes.
   The example marks deletions with strikethrough, underlines additions and
   requires the reviewer to acknowledge the displayed revision. Switching
   layouts clears this acknowledgement. The Vue fix restores the base text
   on returning to side-by-side mode. Existing props and events still apply.
4. Sign the comparison with a server key. Cover the task, actor, version,
   revision, snapshot digest and draft hash. On submission lock the task,
   reauthorize, recompute the comparison and verify its signature and the
   requested revision. This ties the vote to the comparison delivered to that
   actor. An acknowledgement cannot establish how carefully a person read it.
5. On reassignment or revocation clear the old screen and refresh the inbox.
   The example also refreshes on focus and page restoration. In a live host,
   invalidate immediately on assignment and access events. Use the same
   refresh after a conflict. Reconcile an unknown outcome with Workflows
   before offering another decision.

Run the example on an isolated test machine with PHP 8.4, PostgreSQL 18 tools,
Node 26, Playwright Chromium and the installed sibling packages. From the
repository root, with the database environment variables unset so the harness
creates a disposable cluster, run the following command.

```sh
node_modules/.bin/playwright test -c tests/e2e/playwright.config.mjs review-inbox review-history
```

The stand uses a single tenant, fixtures for identity and an immediate
post-commit delivery. Its test-only user query parameter, HTTP headers,
schema setup and application key belong exclusively in this isolated stand.
In production use the authenticated session, CSRF protection, the host's
existing workflow store and an outbox with durable retries. Preserve the
human voter's identity there. No package schema changes are required.
To roll back, hide the example entry point, keep the direct route restriction
and use the host's own review screen for outstanding tasks.

## Retention

Every reason protects a particular checkpoint. Access still requires current permissions
on the text and all sources. A hold cannot restore deleted content or grant access.
Install both source lookup index migrations before enabling workbook assignments and releases.

| Owner | Scope | End of protection |
| --- | --- | --- |
| Review assignment | Text revision and each local workbook revision | Explicit hold release or `retainUntil` (`retain_until` over HTTP). Omit for indefinite retention. `dueAt` is the voting deadline. Delegation and the vote keep the evidence. |
| Review manual, comment, review base, exchange source and report holds | One named revision per owner and reference | Explicit release or `expiresAt`. Use a separate owner reference for each reason. The owner type `review.approval` is reserved for assignments. |
| Legacy pin | One text revision | Unpin or pin expiry |
| Host publication (Vaulter OfficePublications) | Original and reader copy, plus attachment under host file policy | Publication deadline. Withdrawal immediately ends reader access. Register the host prune protection independently. |
| Exchange release | Text revision and each local workbook revision | Revocation or release expiry. Purge expired releases and reconcile orphaned Media pins. |

Use UTC deadlines at whole-second precision. At the deadline the reason no longer protects
the checkpoint. For example, pass `dueAt: $voteDeadline, retainUntil: $evidenceDeadline`
to `BindRevisionApprovalInput`. Set the latter far enough beyond the vote for the release
to commit. When the evidence window ends, retain the authoritative decision in Workflows.
Approval rows can disappear with a pruned text revision. A receipt records an earlier result.
Check current holds before acting on it.

Keep `pins.enforce_retention` enabled. Legacy indefinite Review holds and pins may set
Documents' shared `keep_forever` flag. Only request `releaseRetention: true` when the
storage owner approves clearing that flag and there is no independent permanent retention.
Releasing a timed hold leaves the flag untouched. Repeating a release on a retained row
returns false (HTTP 204) without a second event. A missing row is still a 404.
Restore evaluates current deadlines on the original revision IDs. It never copies expired
or released reasons onto a new head. Other protections and the Documents history limit
still apply after the last reason ends.

For a local workbook use `sheets.workbook_revision`, the canonical node ID and the
Documents revision ID for a `vaulter/spreadsheet` checkpoint on this drive. Each
manifest source inherits the active parent reason. Review and Exchange lock the text
and then the workbooks in node order. If pruning won, the operation fails atomically.
A restored database needs a consistent snapshot of Documents, Review, Exchange and
Media. Reconcile current owner records and deadlines before resuming pruning.
For rollback pause pruning before deploying a version unaware of the workbook references.

The Sheets adapter supplies a selector with `sheet_id`, `table_id`, ordered `row_ids`
and `column_ids`, plus `calculated_position` in the resolved value and
`value_sha256` from its `value_digest`. Verify position, selector and value with
the source owner before approval and release. Retention validates checkpoint identity.
Opaque source kinds such as `sheets.cell` and `sheets.workbook_ref` continue to
require retention by their external owner.

## Release a workbook value

For a Sheets installation, register the release resolver in the host. Match the
HTTPS origin and path prefix used by the Tiptap WorkbookReference extension.
The default resolver in a standalone Exchange installation resolves no links.

```php
use Vaulter\EditorPro\Contracts\EmbeddedSourceResolver;
use Vaulter\EditorPro\Exchange\Policies\WorkbookReleaseSources;
use Vaulter\Sheets\Operations\WorkbookReviewSource;

$this->app->scoped(EmbeddedSourceResolver::class, static fn ($app) => new WorkbookReleaseSources(
    $app->make(WorkbookReviewSource::class)->freeze(...),
    'https://office.example',
    '/office/workbooks',
));
```

Insert a single ordinary link mark on the label for each reviewed value.
A link for one cell looks like
`https://office.example/office/workbooks/BOOK/tables/budget?rows=total&cols=amount&sheet=summary&rev=CHECKPOINT`.
Replace BOOK and CHECKPOINT with canonical IDs and use the exact sheet ID.
This resolver accepts only pinned semantic links under that prefix. It never
fetches the URL. Each unique link contributes one source. The converter replaces
each marked text run with the formatted value. Keep the label in one run.
For multiple sources, bind one entry per distinct link. A cell range is displayed
in selector order with columns separated by ` | ` and rows by ` / `.

```php
use Vaulter\EditorPro\Exchange\Data\CreateReleaseInput;
use Vaulter\EditorPro\Exchange\ExchangeManager;
use Vaulter\EditorPro\Review\Data\ApprovalSourceInput;
use Vaulter\EditorPro\Review\Data\BindRevisionApprovalInput;
use Vaulter\EditorPro\Review\ReviewManager;
use Vaulter\Sheets\Operations\DriveWorkbookReviewSource;

$frozen = $drive->extension(DriveWorkbookReviewSource::class)->freeze(
    $bookId, $checkpointId, $sheetId, 'budget', ['total'], ['amount'],
);
$binding = app(ReviewManager::class)->approvals($drive)->bind(
    $textId, $textRevisionId, new BindRevisionApprovalInput(
        'workflows', $assignmentId, $assigneeSubject,
        sources: [new ApprovalSourceInput(...$frozen)],
        retainUntil: $evidenceDeadline,
    ),
);

// Run this part only after Workflows has recorded the approved outcome.
$release = app(ExchangeManager::class)->releases($drive)->create(
    $textId, $textRevisionId, new CreateReleaseInput(approvalId: $binding->id),
);
```

Review resolves each local source again at binding. Exchange compares all
selectors, calculated positions, values, formats and digests before conversion
and checks the assignment hold under lock at commit. A release carrying an
approval ID requires an exact text revision and uses its original body.
It omits current draft discussions and separately stored layout metadata.
Do not pass projection options or client-supplied source values.

Persist the HTTP request and its Idempotency-Key before submitting. If the
response is lost, resend the same request and key during receipt retention.
The Vue release control retains the key while mounted. After receipt expiry
reconcile the release list by approval and revision before publishing again.
Download by release ID to retrieve the stored bytes. Repeating conversion can
change file metadata. Permission checks include all frozen sources on replay,
metadata reads and download. A refused download emits
`Vaulter\EditorPro\Exchange\Events\ReleaseSourceDenied` with only the release
ID and operation. Record this event in the host audit stream.

The optional `office-sheets` test group in `WorkbookReleaseTest.php` requires
`axiomasoft/vaulter-sheets`, the DOCX CLI and a Sheets runtime on PATH or
`VAULTER_SHEETS_CLI` pointing to its Node entry. Use isolated PostgreSQL for
the two process races. The group is registered only with Sheets installed.

## Showing an assistant's text change in Review

An assistant proposes one exact replacement. The reviewer decides on that
proposal in Workspace. The document owner executes the authorized command.
A committed receipt records the change. Approving a specific revision for
release requires its own workflow decision.

Enable the optional AI Review mirror for `text.replace_exact@1` after installing
the AI and Review migrations. Bind `ProposalVisibilityPolicy` to the current
viewer's rights on the project, document, proposal and target block. Supply the
AI worker's `ApprovedCommandContextResolver` for current edit authority. The
Review port accepts trusted deliveries from that adapter. Keep it private.
The host can withhold the chat and still authorize the decision card. Without
the policy, proposal cards stay hidden and manual suggestions remain available.
A spreadsheet-backed estimate comment stays a comment with its own source
anchor. Do not represent it as a second text replacement.

The adapter sends `OfficeMirrorState` to `ProposalMirrorPort::project`.
Use the following identifiers for each decision.

| Field | Meaning |
| --- | --- |
| `proposalId` and `sourceVersion` | Stable Office proposal UUID and monotonic lifecycle version |
| `initiatorSubject`, `decidedBySubject` | Requester and actual decision maker |
| `executorSubject` | Actor on whose authority the owner performed the committed write |
| `decisionId` | External decision command identifier |
| `commandId`, `receiptId` | Owner write command and committed receipt UUID |
| `planDigest`, generation, base position and target | Frozen plan digest and original block, range and replacement |

The last three optional constructor arguments are `executorSubject`,
`decisionId` and `commandId`. Each identifier takes up to 255 bytes without
control characters. The v1 event hash stays stable across adapter versions.
A newer adapter can supply missing identifiers for a linked suggestion. An
older worker can replay that version without clearing evidence. Changing a
recorded identifier returns `IdentityMismatch`. The client receives these facts through
`office_evidence`, plus `before`, `after` and `receipt_id`. Keep prompts, chat
messages and provider payloads out of every field. The view prints “Not
recorded” when historical executor evidence is absent.

Pass `receiptUrl(proposalId, receiptId)` to `VaulterTrackedChangesPanel` for
a result page that independently checks access and displays the receipt and
current verification status. Omit `proposalUrl` when Workspace is disabled.
Remount the panel whenever its actor, permissions, project, document or
generation changes. For example, key the component with
`JSON.stringify([accessScope, nodeId, generation])`, where the host refreshes
`accessScope` on account, project or rights changes.

### Recovering missed deliveries

Schedule `vaulter-ai:review-reconcile` in the host. For a missed delivery,
reconcile the same tenant twice. A committed delivery may arrive first.
Review uses the original target and receipt, checks current edit authority
and visibility, then records one closed suggestion. Verify the same proposal,
change and receipt on the second read, with no second document write. A
declined delivery records a rejection and leaves the document intact.

If authority or evidence was unavailable, the adapter can acknowledge
`WorkspaceOnly`. Ordinary polling may have no remaining pending delivery.
After access is restored, the trusted adapter may explicitly redeliver the
same committed or declined event with its complete target and current
context. A missing edit context, changed generation, or blocked legacy
attachment still prevents materialization. Use the AI reconciliation
command's tenant-scoped `--backfill` for legacy attachments and
`--retry-failed` for exhausted deliveries. Investigate `IdentityMismatch`
against the source record before retrying. Never reissue a document write to
repair its history.
