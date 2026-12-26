<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Lab\RunLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Read a run's log from the terminal.
 *
 * The log lives in the cache, and the only reader was the page. When a run goes
 * wrong the transcript is the first thing you want and the page shows a summary
 * of it, so debugging meant guessing. Tinker is not an option here — it hangs
 * without a tty.
 */
final class DocsRunLog extends Command
{
    protected $signature = 'docs:runlog {run? : the run id; omitted lists recent runs}';

    protected $description = 'Print a document-lab run log, transcript included';

    public function handle(): int
    {
        $run = $this->argument('run');

        if ($run === null) {
            $keys = DB::table('cache')->where('key', 'like', '%flabs:run:%:meta')->pluck('key');

            foreach ($keys as $k) {
                $this->line(preg_replace('/^.*flabs:run:(.*):meta$/', '$1', $k));
            }

            return self::SUCCESS;
        }

        $log = new RunLog($run);
        $meta = $log->meta();

        $this->line('state: '.($meta['state'] ?? '?'));

        foreach ($log->entries() as $e) {
            $this->line('--- '.$e['type'].' @ '.($e['at'] ?? ''));

            foreach ($e as $k => $v) {
                if (in_array($k, ['type', 'at', 'seq'], true)) {
                    continue;
                }

                $this->line("  {$k}: ".(is_scalar($v) ? (string) $v : json_encode($v)));
            }
        }

        return self::SUCCESS;
    }
}
