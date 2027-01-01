<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Vaulter\Documents\Data\Comments\AddCommentInput;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Documents\Operations\CommentOperations;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Contracts\DriveExtension;
use Vaulter\Drive\Exceptions\Profiles\ProfileRestrictionException;
use Vaulter\Drive\Profiles\Profile;
use Vaulter\Drive\Profiles\ProfileProvider;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Exchange\Exceptions\ExchangeException;
use Vaulter\EditorPro\Exchange\Repositories\ExchangeLookup;
use Vaulter\EditorPro\Exchange\Repositories\ExchangeReviewStateStore;
use Vaulter\EditorPro\Exchange\Tests\TestCase;
use Vaulter\EditorPro\Review\EditorProReviewServiceProvider;
use Vaulter\EditorPro\Review\Operations\AnchoredCommentOperations;
use Vaulter\Kernel;

final class ExportCommentsWithoutReviewTest extends TestCase
{
    use DatabaseMigrations;

    protected function getPackageProviders($app): array
    {
        return array_values(array_diff(parent::getPackageProviders($app), [EditorProReviewServiceProvider::class]));
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('vaulter-drive.profiles.providers', [CommentsDisabledProfile::class]);
    }

    public function test_documents_pages_include_replies_and_enforce_the_export_cap(): void
    {
        self::assertNotContains(AnchoredCommentOperations::class, app(Kernel::class)->extensions()->handlerKeys(DriveExtension::class));
        [$drive, $node, $document] = $this->createDocument();
        $documents = app(DocumentsManager::class);
        $comments = $documents->comments($drive);
        $root = $comments->add($node, new AddCommentInput('Root'));
        for ($i = 0; $i < 200; $i++) {
            $comments->add($node, new AddCommentInput("Reply $i", parentId: $root->id));
        }

        $store = app(ExchangeReviewStateStore::class);
        $resolved = false;
        $this->app->resolving(CommentOperations::class, static function () use (&$resolved): void {
            $resolved = true;
        });
        $threads = $store->loadDiscussions($drive, $node->id, $document['id'], $document['collab_epoch']);
        self::assertTrue($resolved);
        self::assertCount(201, $threads[0]['comments']);
        expect(fn () => $store->loadDiscussions($drive, $node->id, $document['id'], $document['collab_epoch'], maxComments: 200))
            ->toThrow(ExchangeException::class);
    }

    public function test_disabled_profile_hides_existing_comments(): void
    {
        [$drive, $node, $document] = $this->createDocument();
        $documents = app(DocumentsManager::class);
        $documents->comments($drive)->add($node, new AddCommentInput('Private'));

        $storage = $drive->model();
        $storage->forceFill(['profile' => 'no-comments'])->save();
        $drive = app(Vaulter::class)->drive($storage)->actingAs(AccessTestHelpers::user(1));
        expect(fn () => $documents->comments($drive)->list($node))->toThrow(ProfileRestrictionException::class);
        self::assertSame([], app(ExchangeReviewStateStore::class)->loadDiscussions($drive, $node->id, $document['id'], $document['collab_epoch']));
    }

    private function createDocument(): array
    {
        $storage = AccessTestHelpers::storage();
        AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);
        $drive = app(Vaulter::class)->drive($storage)->actingAs(AccessTestHelpers::user(1));
        $documents = app(DocumentsManager::class);
        $node = $documents->in($drive)->create('plain-comments', 'vaulter/rich-text', [
            'type' => 'doc',
            'content' => [['type' => 'paragraph']],
        ]);
        $document = app(ExchangeLookup::class)->documentForNode($node->id);

        return [$drive, $node, $document];
    }
}

final class CommentsDisabledProfile extends ProfileProvider
{
    public function profile(Profile $profile): Profile
    {
        return $profile->key('no-comments')->comments(false);
    }
}
