<?php

declare(strict_types=1);

namespace LabChartMail;

use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

final class MailProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->app['events']->listen(MessageSent::class, static function (MessageSent $event): void {
            $message = $event->sent->getOriginalMessage();
            $id = $message->getHeaders()->get('X-Chart-Case')?->getBodyAsString();
            if (! in_array($id, Cases::IDS, true)) {
                throw new RuntimeException('The sent mail is not one of this run\'s authored cases.');
            }
            $file = getenv('CHART_MAIL_RUN').'/mail/'.$id.'.eml';
            $stream = fopen($file, 'x');
            if ($stream === false) {
                throw new RuntimeException('A duplicate mail or existing MIME artifact must not be overwritten.');
            }
            fwrite($stream, $message->toString());
            fclose($stream);
        });
    }
}
