<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Console;

use Illuminate\Console\Command;
use Packman\Attributes\Internal;
use Vaulter\EditorPro\Exchange\ExchangeManager;
use Vaulter\EditorPro\Exchange\Runtime\DocxTempFiles;

/** Reclaims stale exchange leases and purges expired jobs, releases and their blob pins. */
#[Internal]
final class RecoverExchangeJobsCommand extends Command
{
    protected $signature = 'vaulter-editor-pro-exchange:recover
        {--limit=100 : Maximum records processed per phase}
        {--skip-releases : Retain expired releases and their blob pins}';

    protected $description = 'Reclaim stale exchange leases and purge expired jobs, releases and their blob pins';

    public function handle(ExchangeManager $exchange, DocxTempFiles $tempFiles): int
    {
        $rawLimit = $this->option('limit');
        $limit = is_numeric($rawLimit) && (int) $rawLimit > 0 ? (int) $rawLimit : 100;

        $reclaimed = $exchange->reclaimExpiredLeases($limit);
        $purgedJobs = $exchange->purgeExpiredJobs(limit: $limit);
        $purgedReleases = $this->option('skip-releases') ? 0 : $exchange->purgeExpiredReleases($limit);

        $this->components->info(sprintf(
            'Recovered %d exchange job(s), purged %d expired exchange job(s) and %d expired release(s).',
            count($reclaimed),
            $purgedJobs,
            $purgedReleases,
        ));

        $this->components->info(sprintf('Swept %d stale DOCX temp file(s).', $tempFiles->sweep()));

        return self::SUCCESS;
    }
}
