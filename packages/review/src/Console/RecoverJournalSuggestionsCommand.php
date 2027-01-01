<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Console;

use Illuminate\Console\Command;
use Override;
use Packman\Attributes\Internal;
use Vaulter\EditorPro\Review\Operations\FinalizeJournalSuggestions;

#[Internal]
final class RecoverJournalSuggestionsCommand extends Command
{
    #[Override]
    protected $signature = 'vaulter-editor-pro-review:recover {--limit=100 : Maximum pending documents to check}';

    #[Override]
    protected $description = 'Recover pending review decisions after collaboration journal settlement';

    public function handle(FinalizeJournalSuggestions $suggestions): int
    {
        $limit = $this->option('limit');
        $count = $suggestions->recover(is_numeric($limit) && (int) $limit > 0 ? (int) $limit : 100);
        $this->components->info(sprintf('Finalized %d journal decision(s).', $count));

        return self::SUCCESS;
    }
}
