<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Console;

use Illuminate\Console\Command;
use Override;
use Packman\Attributes\Internal;
use Vaulter\EditorPro\Exchange\ExchangeManager;
use Vaulter\EditorPro\Exchange\Operations\FinalizeJournalImport;
use Vaulter\EditorPro\Exchange\Repositories\ExchangePinRepository;
use Vaulter\EditorPro\Exchange\Runtime\DocxTempFiles;

/** Finalizes journal imports, reclaims stale exchange leases and purges expired jobs, releases and their blob pins. */
#[Internal]
final class RecoverExchangeJobsCommand extends Command
{
    #[Override]
    protected $signature = 'vaulter-editor-pro-exchange:recover
        {--limit=100 : Maximum records processed per phase}
        {--skip-releases : Skip release expiry and release pin cleanup}';

    #[Override]
    protected $description = 'Finalize journal imports, reclaim stale exchange leases and purge expired jobs, releases and their blob pins';

    public function handle(
        ExchangeManager $exchange,
        DocxTempFiles $tempFiles,
        FinalizeJournalImport $imports,
        ExchangePinRepository $pins,
    ): int {
        $rawLimit = $this->option('limit');
        $limit = is_numeric($rawLimit) && (int) $rawLimit > 0 ? (int) $rawLimit : 100;

        $reclaimed = $exchange->reclaimExpiredLeases($limit);
        $finalized = $imports->recover($limit);
        $purgedJobs = $exchange->purgeExpiredJobs(limit: $limit);
        $skipReleases = $this->option('skip-releases') === true;
        $purgedReleases = $skipReleases ? 0 : $exchange->purgeExpiredReleases($limit);
        $releasedPins = $pins->recover($limit, $skipReleases);

        $this->components->info(sprintf(
            'Recovered %d exchange job(s), purged %d expired exchange job(s) and %d expired release(s).',
            count($reclaimed),
            $purgedJobs,
            $purgedReleases,
        ));

        $this->components->info(sprintf('Finalized %d journal import(s).', $finalized));
        $this->components->info(sprintf('Released %d orphaned Media pin(s).', $releasedPins));
        $this->components->info(sprintf('Swept %d stale DOCX temp file(s).', $tempFiles->sweep()));

        return self::SUCCESS;
    }
}
