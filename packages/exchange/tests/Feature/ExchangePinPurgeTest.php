<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Configuration\TenancyOptions;
use Vaulter\Contracts\Tenancy\TenantResolver;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Contracts\DriveHandle;
use Vaulter\Drive\Data\Snapshots\NodeSnapshot;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Exchange\Data\CreateReleaseInput;
use Vaulter\EditorPro\Exchange\Data\RegisterExchangeJobInput;
use Vaulter\EditorPro\Exchange\Enums\ExchangeJobKind;
use Vaulter\EditorPro\Exchange\ExchangeManager;
use Vaulter\EditorPro\Exchange\Repositories\DocumentReleaseRepository;
use Vaulter\EditorPro\Exchange\Repositories\ExchangeJobRepository;
use Vaulter\EditorPro\Exchange\Tests\TestCase;
use Vaulter\Testing\Tenancy\MutableTenantResolver;

final class ExchangePinPurgeTest extends TestCase
{
    use DatabaseMigrations;

    public function test_subtree_purge_releases_only_its_own_pins_and_leaves_existing_orphans_for_recovery(): void
    {
        $resolver = new MutableTenantResolver;
        app()->instance(TenancyOptions::class, new TenancyOptions(true, $resolver::class));
        app()->instance(TenantResolver::class, $resolver);
        $resolver->tenant = '43';
        $orphan = $this->createOwners($this->drive(), 'Unrelated');
        $this->deleteOwners($orphan);

        $resolver->tenant = '42';
        $drive = $this->drive();
        $folder = $drive->folders()->create('Doomed');
        $first = $this->createOwners($drive, 'First', $folder);
        $second = $this->createOwners($drive, 'Second', $folder);
        $survivor = $this->createOwners($drive, 'Survivor');

        $drive->nodes()->trash($folder);
        $this->assertPins([$first, $second, $survivor, $orphan]);

        DB::enableQueryLog();
        $drive->withIdempotencyKey('purge-subtree')->trash()->purge($folder);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertPins([$survivor, $orphan]);
        foreach ($queries as $query) {
            $sql = strtolower($query['query']);
            if (str_contains($sql, 'blob_references') && (str_contains($sql, 'document_exchange_jobs') || str_contains($sql, 'document_releases'))) {
                self::fail('Purge must not reconcile exchange pins against all owners: '.$sql);
            }
        }

        $resolver->tenant = null;
        $this->artisan('vaulter-editor-pro-exchange:recover')->assertSuccessful();
        $this->assertPins([$survivor]);
    }

    public function test_recovery_limits_orphan_cleanup_and_respects_skip_releases(): void
    {
        $drive = $this->drive();
        $first = $this->createOwners($drive, 'First');
        $second = $this->createOwners($drive, 'Second');
        $this->deleteOwners($first);
        $this->deleteOwners($second);

        $this->artisan('vaulter-editor-pro-exchange:recover', ['--limit' => 1, '--skip-releases' => true])->assertSuccessful();
        $pins = DB::table(app(DatabaseOptions::class)->table('blob_references'));
        self::assertSame(1, (clone $pins)->where('owner_type', ExchangeJobRepository::SOURCE_PIN_OWNER)->count());
        self::assertSame(1, (clone $pins)->where('owner_type', ExchangeJobRepository::OUTPUT_PIN_OWNER)->count());
        self::assertSame(2, (clone $pins)->where('owner_type', DocumentReleaseRepository::RELEASE_PIN_OWNER)->count());

        $this->artisan('vaulter-editor-pro-exchange:recover')->assertSuccessful();
        $this->assertPins([]);
    }

    private function drive(): DriveHandle
    {
        $storage = AccessTestHelpers::storage();
        AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);

        return app(Vaulter::class)->drive($storage)->actingAs(AccessTestHelpers::user(1));
    }

    /** @return array{job: string, release: string} */
    private function createOwners(DriveHandle $drive, string $name, ?NodeSnapshot $parent = null): array
    {
        $node = app(DocumentsManager::class)->in($drive)->create($name, parent: $parent);
        $exchange = app(ExchangeManager::class);
        $job = $exchange->forDrive($drive)->register($node, new RegisterExchangeJobInput('export', ExchangeJobKind::Export))['job'];
        $release = $exchange->releases($drive)->create($node, null, new CreateReleaseInput);

        return ['job' => $job->id, 'release' => $release->id];
    }

    /** @param array{job: string, release: string} $owners */
    private function deleteOwners(array $owners): void
    {
        $tables = app(DatabaseOptions::class);
        DB::table($tables->table('document_exchange_jobs'))->where('id', $owners['job'])->delete();
        DB::table($tables->table('document_releases'))->where('id', $owners['release'])->delete();
    }

    /** @param list<array{job: string, release: string}> $owners */
    private function assertPins(array $owners): void
    {
        $pins = DB::table(app(DatabaseOptions::class)->table('blob_references'));
        foreach ([
            ExchangeJobRepository::SOURCE_PIN_OWNER => 'job',
            ExchangeJobRepository::OUTPUT_PIN_OWNER => 'job',
            DocumentReleaseRepository::RELEASE_PIN_OWNER => 'release',
        ] as $type => $key) {
            self::assertEqualsCanonicalizing(array_column($owners, $key), (clone $pins)->where('owner_type', $type)->pluck('reference_key')->all(), $type);
        }
    }
}
