<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use LabChartMail\Cases;
use LabChartMail\ChartMail;
use LabChartMail\Provenance;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\ConsoleOutput;

$app = require __DIR__.'/bootstrap.php';
$job = Provenance::json(getenv('CHART_MAIL_RUN').'/chart-mail-job.json');
if (($argv[1] ?? '') === 'produce') {
    Provenance::installed(dirname(__DIR__));
    Schema::create('jobs', static function (Blueprint $t): void {
        $t->bigIncrements('id');
        $t->string('queue')->index();
        $t->longText('payload');
        $t->unsignedTinyInteger('attempts');
        $t->unsignedInteger('reserved_at')->nullable();
        $t->unsignedInteger('available_at');
        $t->unsignedInteger('created_at');
    });
    Schema::create('failed_jobs', static function (Blueprint $t): void {
        $t->id();
        $t->string('uuid')->unique();
        $t->text('connection');
        $t->text('queue');
        $t->longText('payload');
        $t->longText('exception');
        $t->timestamp('failed_at')->useCurrent();
    });
    foreach (Cases::IDS as $id) {
        Mail::to('reader@example.invalid')->queue(new ChartMail($id, $job['settings'], $job['nonce']));
    }
    file_put_contents(getenv('CHART_MAIL_RUN').'/chart-mail-producer.json', json_encode(['pid' => getmypid(), 'queued' => DB::table('jobs')->count()], JSON_THROW_ON_ERROR));
    echo '@chart-mail '.json_encode(['phase' => 'produce', 'nonce' => $job['nonce'], 'pid' => getmypid()], JSON_THROW_ON_ERROR)."\n";
} elseif (($argv[1] ?? '') === 'work') {
    $exit = $app->make(Kernel::class)->handle(new ArrayInput(['command' => 'queue:work', '--stop-when-empty' => true, '--tries' => 1,
        '--sleep' => 0, '--timeout' => $job['settings']['worker_timeout']]), new ConsoleOutput);
    file_put_contents(getenv('CHART_MAIL_RUN').'/chart-mail-worker.json', json_encode(['pid' => getmypid(), 'remaining' => DB::table('jobs')->count(),
        'failed_jobs' => DB::table('failed_jobs')->count(), 'exit' => $exit], JSON_THROW_ON_ERROR));
    echo '@chart-mail '.json_encode(['phase' => 'work', 'nonce' => $job['nonce'], 'pid' => getmypid()], JSON_THROW_ON_ERROR)."\n";
    exit($exit);
} else {
    throw new RuntimeException('Unknown chart-mail host command.');
}
