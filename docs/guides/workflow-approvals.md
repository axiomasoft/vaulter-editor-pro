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
