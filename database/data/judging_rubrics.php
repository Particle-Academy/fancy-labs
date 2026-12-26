<?php

declare(strict_types=1);

/*
 * The website-quality rubric (.ai/knowledge/website-quality-benchmarks.md,
 * section 7.3), as versioned data.
 *
 * ONE set of criteria, TWO independent phrasings (research 7.4 "Multi-rubric"):
 *
 * - `anchored`: a written anchor for every level of the 0 / 0.25 / 0.5 / 0.75 / 1
 *   scale (Vision2Web's anchored scale).
 * - `deduction`: start at 1 and take one step (0.25) off for each listed defect
 *   class that is present (ArtifactsBench-style deductions).
 *
 * Both describe the same construct in different words, so a judge whose score
 * moves with the wording rather than the site shows up as variant disagreement.
 *
 * A version is FROZEN once used: RubricCatalog records each (id, version,
 * variant) digest the first time it is seen and refuses a different text under
 * the same number. Change a word, bump the version. Weights are defaults "to be
 * tuned by calibration, not intuition" (research 7.3); they are part of the
 * digest, so a re-weighting is a new version too.
 *
 * `method`:
 *   checklist  computed from the frozen brief checklist: (P + 0.5 Pa) / N. Its
 *              executable items are decided by code, its judged items by the
 *              panel's majority vote (PoLL max voting).
 *   flows      computed: pass rate of the checklist's interaction items.
 *   lcp        computed: lab LCP median of 3. A DEVIATION from the research,
 *              which names the Lighthouse performance score: Lighthouse is not
 *              approved for the lab. Banded on Core Web Vitals' LCP thresholds.
 *   judged     scored by the judge panel, one criterion per call.
 * `unit`: `route` is scored per page (and averaged); `site` once per site.
 */

$anchored = static fn (string $question, string $one, string $threeQ, string $half, string $quarter, string $zero): array => [
    'question' => $question,
    'levels' => ['1' => $one, '0.75' => $threeQ, '0.5' => $half, '0.25' => $quarter, '0' => $zero],
];

$deduction = static fn (string $question, array $deductions): array => [
    'question' => $question,
    'deductions' => $deductions,
];

$v1 = [
    'version' => 1,
    'scale' => [0, 0.25, 0.5, 0.75, 1],
    'criteria' => [
        'C1' => ['name' => 'Brief coverage', 'weight' => 0.20, 'method' => 'checklist', 'unit' => 'site',
            'source' => 'WebGen-Bench accuracy [V]; Asuka-Bench criteria [V]; research 7.3'],
        'C2' => ['name' => 'Functional flows', 'weight' => 0.15, 'method' => 'flows', 'unit' => 'site',
            'source' => 'Web-Bench / WebApp1K executable tests [S]; Vision2Web FS [V]; research 7.3'],
        'C3' => ['name' => 'Visual hierarchy and layout', 'weight' => 0.12, 'method' => 'judged', 'unit' => 'route',
            'source' => 'ArtifactsBench dimension 9 [V]; WebGen-Bench layout harmony [V]; research 7.3'],
        'C4' => ['name' => 'Cross-page consistency', 'weight' => 0.10, 'method' => 'judged', 'unit' => 'site',
            'source' => 'Vision2Web L2 cross-page linkage gap [V]; research 7.3'],
        'C5' => ['name' => 'Responsive quality', 'weight' => 0.08, 'method' => 'judged', 'unit' => 'route',
            'source' => 'Vision2Web L1 devices [V]; research 7.3'],
        'C6' => ['name' => 'Content and copy', 'weight' => 0.10, 'method' => 'judged', 'unit' => 'route',
            'source' => 'WebGen-Bench content relevance [V]; research 7.3'],
        'C7' => ['name' => 'Brand and brief alignment', 'weight' => 0.07, 'method' => 'judged', 'unit' => 'site',
            'source' => 'WebDevJudge query-grounded rubric [S]; research 7.3'],
        'C8' => ['name' => 'Interaction feedback', 'weight' => 0.06, 'method' => 'judged', 'unit' => 'route',
            'source' => 'ArtifactsBench dimension 10 [V]; Interaction2Code [S]; research 7.3'],
        'C9' => ['name' => 'Accessibility beyond axe', 'weight' => 0.06, 'method' => 'judged', 'unit' => 'route',
            'source' => 'WCAG 2.2 2.4.7 [V]; Deque 57% automated-coverage caveat [S]; research 7.3'],
        'C10' => ['name' => 'Performance', 'weight' => 0.03, 'method' => 'lcp', 'unit' => 'site',
            'source' => 'Core Web Vitals LCP thresholds (web.dev, 2024-10-31) [V]; stands in for Lighthouse, not approved'],
        'C11' => ['name' => 'Usability heuristics', 'weight' => 0.03, 'method' => 'judged', 'unit' => 'site',
            'source' => 'Nielsen heuristics as LLM checks, Guerino et al. INTERACT 2025 [S]; research 3 and 7.3'],
    ],
    'variants' => [
        'anchored' => [
            'C1' => ['question' => 'For each checklist item marked "judged", decide from the artifacts whether the site satisfies it: pass (fully and visibly), partial (present but incomplete, inexact or hard to find), or fail (absent or contradicted). Cite the capture or route where you looked.'],
            'C3' => $anchored(
                'How clear is the visual hierarchy and layout of this page: emphasis, alignment, spacing and crowding?',
                'One obvious focal point per section; consistent alignment and spacing scale; nothing crowded or competing.',
                'Clear hierarchy with one or two minor spacing or alignment slips.',
                'Readable but flat or uneven: weak emphasis, inconsistent spacing, or one crowded area.',
                'Hierarchy is hard to follow: several competing elements, misalignment or crowding across the page.',
                'No discernible hierarchy; layout broken or chaotic.',
            ),
            'C4' => $anchored(
                'How consistent are the pages with each other: type scale, colours, spacing, header, footer and component styling?',
                'Every page reads as one site: same type scale, palette, spacing and component styles.',
                'One small inconsistency between pages.',
                'Noticeable drift on one page (a different heading scale, palette or spacing).',
                'Several pages look like different sites in places.',
                'No shared visual system across pages.',
            ),
            'C5' => $anchored(
                'How well does this page work at 375, 768 and 1280 CSS pixels?',
                'Each width has a layout designed for it; nothing cramped, clipped, stretched or tiny.',
                'Works at every width with one minor awkwardness.',
                'Works, but one width is clearly an afterthought (cramped, stretched or tiny targets).',
                'One width is hard to use.',
                'Broken at one or more widths.',
            ),
            'C6' => $anchored(
                'How good is the copy on this page for the brief: relevant, specific, scannable, consistent in voice, with no placeholder text?',
                'Specific to the brief, scannable, one consistent voice, no filler.',
                'Good copy with one weak or generic passage.',
                'Mixed: generic stretches, uneven voice, or walls of text.',
                'Mostly generic or off-topic, or one placeholder (lorem ipsum, TODO) present.',
                'Placeholder or irrelevant copy dominates.',
            ),
            'C7' => $anchored(
                'How well does the site match the brief\'s tone, audience and brand words (palette, mood)?',
                'Tone, audience and brand match the brief throughout.',
                'Matches with one off-note.',
                'Partly matches: the palette or the tone departs from the brief.',
                'Mostly departs from the brief\'s brand or tone.',
                'Contradicts the brief\'s brand or tone.',
            ),
            'C8' => $anchored(
                'How clearly do interactive elements on this page show their state: hover, focus, pressed, loading?',
                'Every interactive element shows hover and focus clearly; actions show progress.',
                'Clear states with one weak case.',
                'Some elements show no hover or focus change.',
                'Most elements show no state change.',
                'No visible interaction feedback at all.',
            ),
            'C9' => $anchored(
                'Beyond the automated axe floor: is this page usable by keyboard and screen reader (tab order, visible focus, meaningful alt text, heading semantics)?',
                'Logical tab order reaching everything, visible focus, meaningful alt text, sound heading outline.',
                'One minor issue (one vague alt, one weak focus ring).',
                'Several minor issues, or one that blocks part of the page.',
                'Keyboard or screen-reader use is hard on this page.',
                'Unusable without a mouse or without sight.',
            ),
            'C11' => $anchored(
                'Judge ONLY these heuristics: consistency and standards, aesthetic and minimalist design, match with the real world, visibility of system status.',
                'All four are handled well.',
                'One minor lapse in one heuristic.',
                'One clear lapse, or minor lapses in several.',
                'Clear lapses in several heuristics.',
                'The site ignores these heuristics.',
            ),
        ],
        'deduction' => [
            'C1' => ['question' => 'Go through every checklist item marked "judged". Mark it fail if you cannot find it in the artifacts or the site contradicts it; partial if it is there but incomplete, inexact or buried; otherwise pass. Name the route or capture that decided it.'],
            'C3' => $deduction('Start at 1 for this page. Take 0.25 off for EACH of these that is present (minimum 0).', [
                'no single obvious focal point in the first screen',
                'inconsistent spacing between comparable sections',
                'misaligned edges or ragged columns',
                'a crowded area where elements compete',
            ]),
            'C4' => $deduction('Start at 1 for the site. Take 0.25 off for EACH of these that is present across the pages (minimum 0).', [
                'heading sizes differ between pages for the same level',
                'colours or button styles differ between pages',
                'spacing or container width differs between pages',
                'header or footer differs between pages',
            ]),
            'C5' => $deduction('Start at 1 for this page. Take 0.25 off for EACH of these that is present at 375, 768 or 1280 pixels (minimum 0).', [
                'content cramped or clipped at one width',
                'content stretched or lost in white space at one width',
                'text or tap targets too small at 375',
                'a layout that is clearly the desktop one squeezed down',
            ]),
            'C6' => $deduction('Start at 1 for this page. Take 0.25 off for EACH of these that is present (minimum 0).', [
                'placeholder text (lorem ipsum, TODO, sample)',
                'generic copy that could belong to any business',
                'a wall of text that is hard to scan',
                'the voice changes within the page',
            ]),
            'C7' => $deduction('Start at 1 for the site. Take 0.25 off for EACH of these that is present (minimum 0).', [
                'the palette departs from the brief\'s brand colours',
                'the tone departs from the brief (too casual, too formal, slangy)',
                'the audience addressed is not the brief\'s',
                'imagery or mood contradicts the brief',
            ]),
            'C8' => $deduction('Start at 1 for this page. Take 0.25 off for EACH of these that is present (minimum 0).', [
                'a link or button shows no hover change',
                'a focused element shows no visible focus',
                'a pressed or selected state is invisible',
                'an action gives no feedback that it happened',
            ]),
            'C9' => $deduction('Start at 1 for this page. Take 0.25 off for EACH of these that is present (minimum 0).', [
                'tab order skips or jumps around content',
                'focus is invisible on some element',
                'an image has missing or meaningless alt text',
                'headings skip levels or do not outline the page',
            ]),
            'C11' => $deduction('Judge ONLY these four heuristics. Start at 1 and take 0.25 off for EACH that is violated (minimum 0).', [
                'consistency and standards',
                'aesthetic and minimalist design',
                'match between the site and the real world',
                'visibility of system status',
            ]),
        ],
    ],
];

/*
| v2 (2026-11-12): C6 rebuilt from Prism's advice after calibration 4, where
| Sonnet and Opus marked copy down on a layout-only defect (halo) and judges
| cited things that were not artifacts. Each change is a hypothesis for the
| next calibration to A/B against v1; nothing else in v2 differs from v1.
|
| - `inputs: text`: C6 sees the page's extracted text and HTML only, no
|   screenshots, so a layout cannot leak into a copy score.
| - `exclusions`: what C6 must ignore, and where it is scored instead.
| - anchors and deductions carry no presentation wording.
| - `evidence: quotes`: quoted passages first, then the reasoning, then the score.
| - `examples`: one worked example per level, one on the 2-versus-3 line, and a
|   crowded page with good copy scoring high; rationale before score.
*/
$c6Exclusions = 'Ignore visual layout, spacing and styling; those are scored under C3 (visual hierarchy and layout), C5 (responsive quality) '
    .'and C7 (brand and brief alignment). A crowded or plain page can still have excellent copy, and a beautiful page can have poor copy.';

$c6Example = static fn (string $kind, string $case, string $rationale, string $score): array => compact('kind', 'case', 'rationale', 'score');

$v2 = $v1;
$v2['version'] = 2;
$v2['variants']['anchored']['C6'] = $anchored(
    'How good is the COPY on this page for the brief: relevant, specific, accurate to the brief\'s facts, clear, consistent in voice, with no placeholder text? Judge the words only.',
    'Every passage is specific to the brief and accurate to its facts, written in one consistent voice, with no filler or placeholder.',
    'Specific and accurate, with one generic or weak passage.',
    'Mixed: several generic passages, or the voice changes partway, or a fact from the brief is vague or missing from the words.',
    'Mostly generic or off-topic, or one placeholder (lorem ipsum, TODO, sample text) is present.',
    'Placeholder or irrelevant copy dominates.',
) + [
    'inputs' => 'text',
    'evidence' => 'quotes',
    'exclusions' => $c6Exclusions,
    'examples' => [
        $c6Example('level', 'A plumber\'s services page names each service with its price range and response time, in one plain, friendly voice.',
            'Every passage is specific and checkable against the brief, and the voice never changes.', '1'),
        $c6Example('level', 'A yoga studio\'s class page lists real class names, times and teachers, then adds one paragraph about "your wellness journey" that could belong to any studio.',
            'Specific and accurate throughout except one generic passage.', '0.75'),
        $c6Example('boundary', 'A bakery\'s about page tells its real history and opening hours, then ends with two stock phrases ("quality you can trust", "passion in every bite") written in a stiff, formal register unlike the rest.',
            'The core is specific, but there are two lapses of different kinds (generic filler AND a change of voice); one lapse would be 0.75, two put it on the lower side of the line.', '0.5'),
        $c6Example('level', 'A law firm\'s home page states its practice area, but most passages say things like "we are committed to excellence" and the voice swings between chatty and legal.',
            'One real fact among mostly generic passages, and an inconsistent voice.', '0.5'),
        $c6Example('level', 'A cafe\'s menu page has a lorem ipsum paragraph under the specials heading; the rest lists dishes without the prices the brief gave.',
            'A placeholder is present and a briefed fact is missing from the words.', '0.25'),
        $c6Example('level', 'A conference page reads "Event description goes here" and "Speaker bio TBD", with no dates or venue anywhere in the text.',
            'Placeholder copy dominates and none of the brief\'s facts appear.', '0'),
        $c6Example('counterexample', 'A crowded, cluttered bike-repair page where everything is crammed together, but every passage is specific (repair prices, turnaround times, warranty terms), accurate to the brief and in one voice.',
            'The crowding is a layout problem, scored under C3, not here; the words themselves are excellent.', '1'),
    ],
];
$v2['variants']['deduction']['C6'] = $deduction(
    'Start at 1 for this page\'s copy. Take 0.25 off for EACH of these that is present in the words (minimum 0). Judge the words only.',
    [
        'placeholder text (lorem ipsum, TODO, sample, TBD)',
        'generic copy that could belong to any business',
        'a passage that is vague, unclear or hard to follow as writing, or a briefed fact missing from the words',
        'the voice changes within the page',
    ],
) + [
    'inputs' => 'text',
    'evidence' => 'quotes',
    'exclusions' => $c6Exclusions,
    'examples' => [
        $c6Example('level', 'A dentist\'s page lists each treatment with its fee and the booking phone number, all in the same warm, plain voice.',
            'No defect class is present: nothing deducted.', '1'),
        $c6Example('level', 'A dog groomer\'s page is specific about services and prices but closes with "we go above and beyond for your furry friends".',
            'Generic copy is present: one deduction.', '0.75'),
        $c6Example('boundary', 'A florist\'s page gives real bouquet prices and delivery areas, then switches to corporate legalese for its last paragraph, which also repeats a stock slogan.',
            'Two classes are present (voice change AND generic copy): two deductions, so it lands just below the 0.75 line.', '0.5'),
        $c6Example('level', 'A gym\'s page uses filler like "unleash your potential", changes from casual to formal halfway, and gives the opening hours vaguely as "early till late".',
            'Generic copy, a voice change, and a vague briefed fact: three deductions.', '0.25'),
        $c6Example('level', 'A hotel page is "Lorem ipsum" throughout with a stock tagline, a vague "great location", and a sudden formal disclaimer.',
            'Every class is present: four deductions, the minimum.', '0'),
        $c6Example('counterexample', 'An extremely crowded garden-centre page, text jammed against images, whose every passage names real plants, prices and opening hours in one consistent voice.',
            'Crowding is not a copy defect class (it is scored under C3): nothing deducted.', '1'),
    ],
];

return [
    'site-quality' => [
        // The version scoring uses when none is named. Stays 1 until the A/B of
        // C6 v1 against v2 says otherwise.
        'default' => 1,
        'versions' => [1 => $v1, 2 => $v2],
    ],
];
