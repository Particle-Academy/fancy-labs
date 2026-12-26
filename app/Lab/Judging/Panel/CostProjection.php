<?php

declare(strict_types=1);

namespace App\Lab\Judging\Panel;

use App\Lab\Judging\Points\ScoringPoints;
use App\Lab\Judging\Rounds\ChangeRequests;
use App\Lab\Judging\Rubrics\RubricCatalog;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * What a planned judge call is EXPECTED to cost, learned from a calibration
 * that ran: the projection beside CostEstimate's worst case.
 *
 * Each of that calibration's recorded calls is re-rendered exactly as it was
 * made (same template, rubric version, point and target), so its text length
 * is known. With text at 4 characters a token (an assumption, stated) and the
 * model's configured tool overhead, what remains of the reported input tokens
 * is the images': their mean per image is the image-token figure. Output is
 * each model's mean reported output. Priced from lab.prices with the largest
 * inference-geography multiplier, as the ledger bills.
 */
final class CostProjection
{
    /** @param array<string,float> $outputTokens model => mean output tokens */
    public function __construct(public readonly float $imageTokens, public readonly array $outputTokens, public readonly int $calls, public readonly int $source) {}

    public static function fromCalibration(int $id): self
    {
        $row = DB::table('judging_calibrations')->find($id) ?? throw new RuntimeException("No calibration {$id}.");
        $plan = json_decode((string) $row->metrics, true)['_plan'] ?? [];
        // Calibrations 1 to 4 ran before the template was recorded: they used v1.
        $template = $plan['prompt_template'] ?? JudgePrompt::TEMPLATE;
        $version = isset($plan['rubric_version']) ? (int) $plan['rubric_version'] : null;
        $before = config('judging.prompt_template');
        config(['judging.prompt_template' => $template]);
        $points = new ScoringPoints;
        $catalog = new RubricCatalog;
        $perImage = [];
        $output = [];
        try {
            $passes = DB::table('judging_passes')->where('calibration_id', $id)->pluck('id');
            $rows = DB::table('judging_scores')->whereIn('pass_id', $passes)->whereNull('error')->whereNotNull('input_tokens')->get();
            $cache = [];
            foreach ($rows as $s) {
                $output[$s->judge_model_id][] = (float) $s->output_tokens;
                $key = "{$s->point_id}|{$s->unit}|{$s->criterion_id}|{$s->rubric_variant}|{$s->judge_id}|{$s->target_round}";
                if (! isset($cache[$key])) {
                    $point = $points->get((int) $s->point_id);
                    $target = (new ChangeRequests)->target($point['brief'], $point['lane_id'], (int) $s->target_round);
                    $call = JudgePrompt::render(JudgeSpec::find((string) $s->judge_id), $catalog->get((string) $s->rubric_id, (string) $s->rubric_variant, $version),
                        (string) $s->criterion_id, (string) $s->unit, $target, $points->pack($point), $points->inspection($point), 0);
                    $cache[$key] = ['chars' => mb_strlen($call->system) + mb_strlen($call->prompt), 'images' => count($call->images)];
                }
                $c = $cache[$key];
                if ($c['images'] > 0) {
                    $overhead = (int) config('lab.prices.models.'.$s->judge_model_id.'.tool_overhead_tokens', 0);
                    $perImage[] = ((int) $s->input_tokens - intdiv($c['chars'], 4) - $overhead) / $c['images'];
                }
            }
        } finally {
            config(['judging.prompt_template' => $before]);
        }
        if ($output === []) {
            throw new RuntimeException("Calibration {$id} has no priced calls to learn from.");
        }

        return new self($perImage === [] ? 0.0 : round(array_sum($perImage) / count($perImage), 1),
            array_map(static fn (array $v): float => round(array_sum($v) / count($v), 1), $output), $rows->count(), $id);
    }

    public function usd(JudgeSpec $judge, int $chars, int $images): float
    {
        $price = config('lab.prices.models.'.$judge->model);
        if (! is_array($price)) {
            throw new PanelRefused("Judge {$judge->id} has no price.");
        }
        $input = intdiv($chars, 4) + (int) ($price['tool_overhead_tokens'] ?? 0) + $images * $this->imageTokens;
        $out = $this->outputTokens[$judge->model] ?? (float) $judge->maxTokens;
        $geo = max(array_map('floatval', (array) config('lab.prices.inference_geo', ['global' => 1.0])));

        return round(($input * (float) $price['input'] + $out * (float) $price['output']) / 1_000_000 * $geo, 6);
    }
}
