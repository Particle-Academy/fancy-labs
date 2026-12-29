<?php

declare(strict_types=1);

namespace LabChartMail;

use FancyCms\Charts\ChartImage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use RuntimeException;
use Symfony\Component\Mime\Email;

final class ChartMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public readonly string $caseId, public readonly array $settings, public readonly string $nonce) {}

    public function build(): static
    {
        $run = getenv('CHART_MAIL_RUN');
        Provenance::installed(dirname(__DIR__));
        // Actual consumer call in the queue worker, not an import or version probe.
        $image = ChartImage::render(Cases::node($this->caseId), options: Cases::options($this->caseId, $this->settings));
        $loaded = Provenance::loaded(dirname(__DIR__), $image->drawn());
        if ($image->drawn()) {
            if (strlen($image->png) > $this->settings['max_artifact_bytes']) {
                throw new RuntimeException('Rendered PNG exceeds the artifact bound.');
            }
            file_put_contents($run.'/images/'.$this->caseId.'.png', $image->png, LOCK_EX);
        }
        $result = ['drawn' => $image->drawn(), 'reason' => $image->reason, 'message' => $image->message, 'alt' => $image->alt,
            'width' => $image->width, 'height' => $image->height, 'notes' => $image->notes, 'nonce' => $this->nonce,
            'worker_pid' => getmypid(), 'loaded' => $loaded,
            'operations' => ['FancyCms\\Charts\\ChartImage::render', ...($image->drawn() ? ['FinePrint\\Render\\Drawing::png'] : [])]];
        $path = $run.'/case-'.$this->caseId.'.json';
        if (file_exists($path)) {
            throw new RuntimeException('Duplicate queued chart job; previous result is preserved.');
        }
        file_put_contents($path, json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $this->withSymfonyMessage(function (Email $email): void {
            $email->getHeaders()->addTextHeader('X-Chart-Case', $this->caseId);
            $email->getHeaders()->addTextHeader('X-Chart-Run', $this->nonce);
        });

        return $this->subject('Orchard '.$this->caseId)->view('chart-mail', ['image' => $image, 'rows' => Cases::ROWS]);
    }
}
