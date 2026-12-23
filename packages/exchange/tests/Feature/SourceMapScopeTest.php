<?php

declare(strict_types=1);

use Vaulter\EditorPro\Exchange\Repositories\ExchangeReviewStateStore;

it('does not share source maps across tenants or disks with identical content digest', function (): void {
    $digest = hash('sha256', 'identical-docx-bytes');

    $scopeA = ExchangeReviewStateStore::sourceMapScopeKey('tenant-a', 'disk-1', 'doc-1', 'rev-1', $digest);
    $scopeB = ExchangeReviewStateStore::sourceMapScopeKey('tenant-b', 'disk-1', 'doc-1', 'rev-1', $digest);
    $scopeOtherDisk = ExchangeReviewStateStore::sourceMapScopeKey('tenant-a', 'disk-2', 'doc-1', 'rev-1', $digest);

    expect($scopeA)->not->toBe($scopeB);
    expect($scopeA)->not->toBe($scopeOtherDisk);
    expect($scopeB)->not->toBe($scopeOtherDisk);
});
