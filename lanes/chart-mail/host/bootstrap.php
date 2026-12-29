<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use LabChartMail\MailProvider;

require dirname(__DIR__).'/vendor/autoload.php';
$run = getenv('CHART_MAIL_RUN');
if (! is_string($run) || ! is_dir($run) || is_file(dirname(__DIR__).'/.env')) {
    throw new RuntimeException('Chart mail needs its private run directory and an environment-free host.');
}
$app = Application::configure(basePath: dirname(__DIR__))
    ->withProviders([MailProvider::class])->withExceptions()->create();
$app->useConfigPath(__DIR__.'/config');
$app->useStoragePath($run.'/storage');
$app->useBootstrapPath($run.'/bootstrap');
foreach (['bootstrap/cache', 'storage/logs', 'storage/framework/views', 'storage/framework/cache', 'storage/framework/sessions'] as $path) {
    if (! is_dir($run.'/'.$path) && ! mkdir($run.'/'.$path, 0777, true)) {
        throw new RuntimeException('Cannot create the private mail framework scratch.');
    }
}
$app->make(Kernel::class)->bootstrap();

return $app;
