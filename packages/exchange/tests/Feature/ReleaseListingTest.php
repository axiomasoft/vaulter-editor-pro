<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Pest\TestSuite;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Exchange\Data\CreateReleaseInput;
use Vaulter\EditorPro\Exchange\ExchangeManager;
use Vaulter\EditorPro\Exchange\Tests\TestCase;

uses(TestCase::class, DatabaseMigrations::class);

it('pages visible releases without exposing other recipients or counting revoked releases against the limit', function (): void {
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode()->firstOrFail(), RoleRegistry::OWNER);
    $owner = AccessTestHelpers::user();
    $drive = app(Vaulter::class)->drive($storage)->actingAs($owner);
    $docs = app(DocumentsManager::class)->in($drive);
    $node = $docs->create('Release pages');
    $revision = $docs->snapshot($node);
    $releases = app(ExchangeManager::class)->releases($drive);
    $hidden = $releases->create($node, $revision, new CreateReleaseInput(expiresAt: new DateTimeImmutable('+1 hour'), recipientSubject: 'user:2'));
    try {
        $ids = [];
        for ($i = 0; $i < 3; $i++) {
            $ids[] = $releases->create($node, $revision)->id;
        }
        sort($ids);
        $releases->revoke($node, $ids[1]);

        /** @var TestCase $http */
        $http = TestSuite::getInstance()->test;
        $http->actingAs($owner);
        $url = "api/vaulter/v1/documents/{$node->id}/releases";
        $http->getJson($url)->assertOk()->assertJsonCount(3, 'data')->assertJsonMissingPath('meta');
        $http->getJson($url.'?per_page=1&include_revoked=0')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $ids[0])->assertJsonPath('meta.per_page', 1)->assertJsonPath('meta.next_cursor', $ids[0]);
        $http->getJson($url.'?per_page=1&include_revoked=0&cursor='.strtoupper($ids[0]))->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $ids[2])->assertJsonPath('meta.next_cursor', null);
        $http->getJson($url.'?cursor='.$ids[0])->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $ids[1])->assertJsonPath('meta.next_cursor', null);
        $http->getJson($url.'?cursor=invalid')->assertUnprocessable();
        $http->getJson($url.'?per_page=0')->assertUnprocessable();
        $http->getJson($url.'?per_page=201')->assertUnprocessable();
    } finally {
        $releases->revoke($node, $hidden->id);
    }
});
