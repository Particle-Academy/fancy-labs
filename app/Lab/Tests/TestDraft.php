<?php

declare(strict_types=1);

namespace App\Lab\Tests;

use App\Lab\Docs\DocTools;
use App\Lab\Feedback\LabBuildError;
use App\Lab\LabHarnessSessions;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Prism\Schema\ArraySchema;
use Prism\Prism\Schema\BooleanSchema;
use Prism\Prism\Schema\EnumSchema;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Throwable;

/**
 * Turn a sentence into a test's spec -- its brief and both expectations -- in either lab.
 *
 * ## Why a drafting step exists at all
 *
 * A test is not a prompt. It is a brief PLUS two expectations written BEFORE the
 * run -- one for the shape of the result, one for its behaviour -- and the whole
 * instrument depends on that order. Expectations inferred from a result are not
 * expectations; they describe whatever happened and pass by construction.
 *
 * So a sentence cannot become a test on its own. This turns it into the fields,
 * the result lands as a DRAFT, and **a person reads it before anything runs.**
 *
 * ## One drafting step for both labs
 *
 * The flow lab had this; the documents lab had none, so a person who wanted a
 * documents test had to ask the Overseer. Every test is the same instrument, so
 * both labs draft the same way, and each adds only what its spec needs: a flow
 * test's required kinds, pause and starting input; a documents test's kind.
 */
final class TestDraft
{
    /**
     * @param  list<string>  $flowKinds  the registry's bare kind names
     * @return array{ok:true, spec:TestSpec}|array{ok:false, message:string}
     */
    public function fromDescription(string $lab, string $description, array $flowKinds = []): array
    {
        $description = trim($description);

        if ($description === '') {
            return ['ok' => false, 'message' => 'Describe what you want tested.'];
        }

        if (! in_array($lab, [TestSpec::LAB_FLOW, TestSpec::LAB_DOCUMENTS, TestSpec::LAB_SITES], true)) {
            return ['ok' => false, 'message' => 'lab must be flow, documents or sites.'];
        }

        $flow = $lab === TestSpec::LAB_FLOW;
        $sites = $lab === TestSpec::LAB_SITES;

        $properties = [
            new StringSchema('title', 'One line, in the words a person would use'),
            new StringSchema('brief', match (true) {
                $flow => 'What the agent is asked to build. No node kind names in it.',
                $sites => 'The page the agent is asked to build: the business, its audience, and EVERY fact the page must state (names, prices, hours, links on example.com hosts).',
                default => 'What document the agent is asked to produce, and who it is for.',
            }),
            new StringSchema('structural', match (true) {
                $flow => 'What a CORRECT GRAPH looks like. Must be falsifiable.',
                $sites => 'What a CORRECT PAGE DOCUMENT looks like: headings, alt text, links, meta. Must be falsifiable.',
                default => 'What a CORRECT FILE looks like: sheets, slides or sections, styling, structure. Must be falsifiable.',
            }),
            new StringSchema('semantic', match (true) {
                $flow => 'What CORRECT BEHAVIOUR looks like, for the given input. Must be falsifiable.',
                $sites => 'Which brief facts must appear exactly, where the call to action must be, and what must NOT be invented. Must be falsifiable.',
                default => 'What would make this document worth sending. Must be falsifiable.',
            }),
        ];
        $required = ['title', 'brief', 'structural', 'semantic'];

        if ($flow) {
            $properties[] = new ArraySchema('mustUseKinds', 'Node kinds the graph must use', new StringSchema('kind', 'a kind name'));
            $properties[] = new BooleanSchema('expectsPause', 'Whether the run should pause for a human');
            $properties[] = new StringSchema('inputJson', 'The JSON object the run starts with -- the payload the brief says arrives. "{}" only if the brief needs no input.');
            array_push($required, 'mustUseKinds', 'expectsPause', 'inputJson');
        } elseif (! $sites) {
            $properties[] = new EnumSchema('kind', 'Which document', DocTools::KINDS);
            $required[] = 'kind';
        }

        try {
            // One hard daily pool across users, labs and worker restarts.
            // Random conversation scopes remain separate; another account or
            // request must not mint another spending allowance.
            $budgetSession = 'test-drafts:'.now('UTC')->format('Y-m-d');
            [$session, $context] = app(LabHarnessSessions::class)->open('draft_'.$lab, (string) config('lab.model'), $lab, $budgetSession);
            // Registry names are task data, kept out of the configured system
            // instruction. The returned kinds are still validated by TestSpec.
            $prompt = $description.($flow ? "\n\nAvailable kinds: ".implode(', ', $flowKinds) : '');
            $response = app(AgentRuntime::class)->sendStructured(
                $session, $prompt,
                new ObjectSchema(name: 'test', description: 'A flabs test spec.', properties: $properties, requiredFields: $required),
                toolNames: [], context: $context,
            );
            LabBuildError::assertProviderFinished($response->response->finishReason, $context->budget->maxOutputTokensPerCall, $response->response->additionalContent['stop_reason'] ?? null);
            $draft = $response->structured();
        } catch (RunNotPermitted $e) {
            // Drafts have one cost ceiling: the shared daily session cap.
            // The SDK can refuse against its rehydrated ledger before the
            // host observer; report that same policy code in either case.
            $code = $e->code() === 'call_budget_exceeded' ? 'session_budget_exceeded' : $e->code();

            return ['ok' => false, 'message' => 'Drafting refused: '.$code.'.'];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Drafting failed: '.$e->getMessage()];
        }

        if (! is_array($draft)) {
            return ['ok' => false, 'message' => 'The model did not return a test.'];
        }

        $input = [];
        if ($flow) {
            $decoded = json_decode((string) ($draft['inputJson'] ?? '{}'), true);

            if (! is_array($decoded)) {
                // Refused rather than dropped: a flow test run with no input
                // starves the graph, and the verdict then blames the agent.
                return ['ok' => false, 'message' => 'The drafted input was not a JSON object; draft again or ask the Overseer.'];
            }

            $input = $decoded;
        }

        return ['ok' => true, 'spec' => new TestSpec(
            lab: $lab,
            title: (string) $draft['title'],
            brief: (string) $draft['brief'],
            structural: (string) $draft['structural'],
            semantic: (string) $draft['semantic'],
            // A sites test has one kind today, so it is not the model's to choose.
            kind: $flow ? null : ($sites ? 'page' : (string) ($draft['kind'] ?? '')),
            // Validated, not filtered: an unknown kind is REFUSED by the spec's
            // own errors(), where it used to be silently dropped here.
            mustUseKinds: $flow ? array_values(array_map('strval', $draft['mustUseKinds'] ?? [])) : [],
            expectsPause: $flow && (bool) ($draft['expectsPause'] ?? false),
            input: $input,
        )];
    }

    public static function system(string $lab): string
    {
        $lines = [
            'You draft TESTS for a lab that measures whether an AI agent can do real work with the Fancy tools.',
            '',
            'A test has a brief and two expectations, and the expectations are written BEFORE the run.',
            'That order is the whole instrument, so both must be things a real result could CONTRADICT.',
            'Never write an expectation that cannot fail. "It works" and "it does the right thing" are not',
            'expectations: nothing observable contradicts them, so every run passes and the lab measures nothing.',
            '',
        ];

        if ($lab === TestSpec::LAB_FLOW) {
            array_push(
                $lines,
                'This is the FLOW lab: the agent builds a fancy-flow workflow graph.',
                '- `structural` is about the GRAPH: which kinds, how they connect, what must reach what.',
                '- `semantic` is about the BEHAVIOUR: what the run must actually do with the input.',
                'The BRIEF is what a person would ask for. Do NOT name node kinds in it; put them in `mustUseKinds`.',
                'State the input fields in the brief, the way a real request would, and give that input in `inputJson`.',
            );
        } elseif ($lab === TestSpec::LAB_SITES) {
            array_push(
                $lines,
                'This is the WEBSITES lab: the agent builds one web page with fancy-cms, judged on its render at 375, 768 and 1280 px.',
                '- The BRIEF states every fact the page must carry: names, prices, hours, figures, links. Use only example.com / example.org / example.net hosts for links.',
                '- `structural` is about the PAGE DOCUMENT: one h1, heading order, image alt text, real link targets, a meta title and description.',
                '- `semantic` names the brief facts that must appear EXACTLY, where the call to action must be, and what must NOT be invented. A page with a made-up price or quote must FAIL it.',
            );
        } else {
            array_push(
                $lines,
                'This is the DOCUMENTS lab: the agent writes a '.implode(', ', DocTools::KINDS).' file.',
                '- `structural` is about the FILE: its parts, formatting and structure, checkable by reading it.',
                '- `semantic` is about whether it is worth sending: a plain, unstyled file must FAIL it.',
            );
        }

        return implode("\n", $lines);
    }
}
