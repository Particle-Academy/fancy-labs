<?php

declare(strict_types=1);

use App\Support\LocalDeploymentData;

$local = LocalDeploymentData::read((string) env('FLABS_LOCAL_CONFIG', base_path('local/lab.json')));
$decided = $local['judging']['family_rule_decided'] ?? 'owner, 2026-11-12, ForceTheQuestion q_cff09788-34c4-432a-ac39-d7c9944c0765: treat Haiku 5.5, Sonnet 5.5 and Opus 5.5 as separate judges for the family rule until a second provider exists';
if (! is_string($decided) || trim($decided) === '') {
    throw new RuntimeException('Local judging provenance must be a non-empty string.');
}

/*
| The website-quality rubric and consensus judging
| (.ai/knowledge/website-quality-benchmarks.md section 7). Every threshold here
| is the research's number; change it here, and the change is recorded with
| every result computed under it.
*/
return [
    'rubric' => 'site-quality',

    // Artifact pack: captures at these widths; CLS/LCP at `vitals_width`, the
    // median of `vitals_runs` fresh loads.
    'capture_widths' => [375, 768, 1280],
    'vitals_runs' => 3,
    'vitals_width' => 375,
    'gates_timeout' => (int) env('FLABS_JUDGING_GATES_TIMEOUT', 900),
    'artifacts_root' => env('FLABS_JUDGING_ROOT', storage_path('app/judging')),

    /*
    | Judges. `family` is the MODEL VENDOR: self-preference and shared training
    | are vendor-level, which is the sense PoLL uses (Command R, Haiku, GPT-3.5).
    |
    | Only Anthropic models can run paid today: the lab's price table
    | (lab.prices.models) and its budget observer price Anthropic only. A judge
    | from another family needs its prices sourced and dated there, a provider
    | key, and SiteBudgetObserver accepting its provider -- an open decision.
    | `temperature` is null = the provider default: prism-harness 0.22's
    | sendStructured takes no temperature (a question for Prism).
    */
    'judges' => [
        // max_tokens is MEASURED, per model, on C6 answers (2026-11-12):
        // calibration 2: Opus used 493 to 512+ and was cut off at 512, so 1024.
        // calibrations 3 and 4 (192 calls): Haiku at most 442 of 512 (no cut-off);
        // Sonnet reached 512 and lost 2 answers to the cut-off, so 1024; Opus at
        // most 693 of 1024. Calibration 6 (rubric v2, quotes before reasoning):
        // Haiku reached 512 on 6 of its first 8 answers and lost them, so 1024.
        // The worst case reserves every output token, so the limit is as large
        // as the answer needs and no larger.
        'haiku-5-5' => ['provider' => 'anthropic', 'model' => 'claude-haiku-5-5', 'family' => 'anthropic', 'line' => 'haiku', 'temperature' => null, 'max_tokens' => 1024],
        'sonnet-5-5' => ['provider' => 'anthropic', 'model' => 'claude-sonnet-5-5', 'family' => 'anthropic', 'line' => 'sonnet', 'temperature' => null, 'max_tokens' => 1024],
        // Opus on rubric v2 reached 997 of 1024 (calibration 7): 1536 before it is cut off.
        'opus-5-5' => ['provider' => 'anthropic', 'model' => 'claude-opus-5-5', 'family' => 'anthropic', 'line' => 'opus', 'temperature' => null, 'max_tokens' => 1536],
    ],

    /*
    | What counts as a FAMILY for the panel rule (at least 2) and the builder
    | exclusion. `vendor` is the research's sense. `model_line` splits a vendor
    | by its `line` (haiku / sonnet / opus): weaker, because lines share a
    | vendor's training, and adopted ONLY by the owner's recorded decision below.
    | Recorded on every pass and calibration. When a second provider is priced,
    | set `vendor` here and nothing else changes.
    */
    'family_rule' => [
        'granularity' => env('FLABS_JUDGING_FAMILY_GRANULARITY', 'model_line'),
        'decided' => $decided,
    ],

    // Model-id prefix => vendor, for finding the BUILDER's family.
    'families' => [
        'claude-' => 'anthropic', 'gpt-' => 'openai', 'o1' => 'openai', 'o3' => 'openai', 'o4' => 'openai',
        'gemini-' => 'google', 'mistral' => 'mistral', 'command' => 'cohere', 'grok' => 'xai', 'deepseek' => 'deepseek', 'llama' => 'meta',
    ],
    // Model-id prefix => line, used only at `model_line` granularity.
    'lines' => ['claude-haiku' => 'haiku', 'claude-sonnet' => 'sonnet', 'claude-opus' => 'opus'],

    'panels' => [
        'default' => ['haiku-5-5', 'sonnet-5-5', 'opus-5-5'],
    ],
    'reference_panel' => ['sonnet-5-5', 'opus-5-5'],

    'panel_rules' => [
        'min_judges' => 3,
        'min_families' => 2,
        'exclude_builder_family' => true,
    ],

    'variants' => ['anchored', 'deduction'],

    // The judge prompt template. v2 (Prism, 2026-11-12): short artifact ids in
    // <artifact> wrappers, evidence as an enum of the listed ids, no gate ids,
    // text-only inputs and verified quotes where a rubric asks. v1 is kept only
    // to reproduce the scores made with it (calibrations 1 to 4).
    'prompt_template' => env('FLABS_JUDGING_PROMPT_TEMPLATE', 'site-judge/v2'),
    'repeats' => ['score' => 1, 'round' => 3, 'calibrate' => 3],

    // Krippendorff (ordinal) per criterion: below this the criterion is flagged
    // UNRELIABLE, dropped from Q and listed for human review.
    'alpha_threshold' => 0.667,

    // Judge selection (research 7.5).
    'selection' => [
        'agreement' => 0.80,
        'repeat_sd' => 0.10,
        'detection' => 0.90,
        'false_drop' => 0.10,
    ],

    // Change-request rounds (research 7.8): defaults to tune on the corpus.
    'rounds' => [
        'max' => 2,
        'mu' => 0.5,
        'lambda' => 1.0,
        'noise_multiplier' => 2.0,
    ],

    // C10 (stands in for the Lighthouse score, not approved): LCP bands.
    'lcp_bands_ms' => ['good' => 2500, 'poor' => 4000],

    // Prompt budget per call: rendered HTML is cut to this many characters.
    'html_chars' => 24000,
];
