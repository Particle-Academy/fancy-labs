<?php

declare(strict_types=1);

namespace App\Lab;

use App\Lab\Feedback\AgentInbox;

/**
 * Push one finding to a reviewing agent, through Genie's AgentInbox.
 *
 * ## Deliberately NOT an MCP proxy
 *
 * This calls exactly one tool with exactly one action — `agentinbox` / `send` —
 * and builds every parameter itself. Nothing from the request reaches the MCP
 * except the finding id, which is resolved against files on disk before it is
 * used.
 *
 * That restraint is the whole design. The Genie endpoint is a single URL that
 * also exposes `manageTerminals`, `runAgent` and `manageProcess` — arbitrary
 * commands and autonomous agents. A generic "forward this to Genie" helper in a
 * web app would hand every one of those to anything that can reach the app, and
 * this app is served on a `.gen` host. One narrow call is a feature; a
 * passthrough would be a privilege escalation wearing a feature's name.
 *
 * ## The FILE is the record, not the message
 *
 * The request is written into the finding's own frontmatter before the DM is
 * attempted, and it stays there whether or not the DM lands. A review that was
 * asked for and never delivered is exactly the state worth being able to see;
 * if the send were the only record, a failed send would be indistinguishable
 * from never having asked.
 *
 * ## Absent configuration is reported, never swallowed
 *
 * With no `FLABS_GENIE_MCP_URL` this returns a plain "not configured" rather
 * than quietly doing nothing. A button that appears to work and doesn't is the
 * failure this lab exists to catch, one level up.
 */
final class ReviewInbox
{
    /**
     * @return array{ok:bool, message:string}
     */
    public function send(string $learningId, ?string $note = null): array
    {
        // A configured agent id still wins, for compatibility; empty falls back to
        // the feedback TAG, which survives a replaced terminal where an id does not.
        $to = trim((string) config('flabs.review_agent_id', '')) ?: trim((string) config('flabs.feedback_agent', ''));

        $learning = (new LearningStore)->find($learningId);

        if ($learning === null) {
            return ['ok' => false, 'message' => "No finding {$learningId}."];
        }

        // Recorded FIRST, so an asked-for review is visible even if the send
        // fails. See the class docblock.
        (new LearningStore)->markForReview($learningId, $note);

        if ($to === '') {
            return ['ok' => false, 'message' => 'Marked for review on disk. No feedback agent is configured.'];
        }

        $sent = app(AgentInbox::class)->send($to, $this->body($learning, $note));

        return $sent['ok']
            ? ['ok' => true, 'message' => 'Sent for review.']
            : ['ok' => false, 'message' => 'Marked for review on disk, but not delivered: '.$sent['message']];
    }

    /**
     * The message body.
     *
     * Carries the finding's own text rather than a pointer to it. A reviewer
     * who has to go and open a file to learn what they are being asked about
     * will read fewer of these, and the whole point is that they get read.
     *
     * @param  array<string,mixed>  $learning
     */
    private function body(array $learning, ?string $note): string
    {
        $lines = [
            'FLABS REVIEW REQUEST — '.$learning['id'],
            '',
            $learning['title'],
            'severity: '.$learning['severity'].'  ·  observed: '.($learning['observedAt'] ?: 'unrecorded'),
            'file: '.$learning['file'],
        ];

        if ($note !== null && trim($note) !== '') {
            $lines[] = '';
            $lines[] = 'What the operator wants looked at:';
            $lines[] = trim($note);
        }

        $lines[] = '';
        $lines[] = '--- the finding ---';
        $lines[] = '';
        $lines[] = trim((string) $learning['content']);

        // Operator notes are the human's own reading and are worth carrying:
        // they are usually the reason the review was asked for.
        foreach ($learning['notes'] ?? [] as $existing) {
            $lines[] = '';
            $lines[] = '--- operator note · '.$existing['at'].' ---';
            $lines[] = $existing['text'];
        }

        return implode("\n", $lines);
    }
}
