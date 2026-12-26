<?php

declare(strict_types=1);

use App\Support\LocalDeploymentData;

$local = LocalDeploymentData::read((string) env('FLABS_LOCAL_CONFIG', base_path('local/lab.json')));
$issueRepo = env('FLABS_ISSUE_REPO', $local['issue_repo'] ?? '');
$feedbackAgent = env('FLABS_FEEDBACK_AGENT', $local['feedback_agent'] ?? '');
if (! is_string($issueRepo) || ! is_string($feedbackAgent)) {
    throw new RuntimeException('Local reporting destinations must be strings.');
}

return [

    /*
    |--------------------------------------------------------------------------
    | Where a finding goes when it is pushed for review
    |--------------------------------------------------------------------------
    |
    | Genie's local MCP endpoint, and the agent ref to DM. Both come from the
    | environment because the URL carries a session token -- it does not belong
    | in a tracked file, and it changes when Genie restarts.
    |
    | Absent, the review button still marks the finding on disk and SAYS the
    | inbox is not configured. It never silently does nothing: a button that
    | looks like it worked and did not is the exact failure this lab exists to
    | catch, one level up.
    |
    | `App\Lab\ReviewInbox` calls ONE tool with ONE action and builds every
    | parameter itself. It is deliberately not a proxy -- the same endpoint also
    | exposes `runAgent` and `manageProcess`, and forwarding arbitrary calls
    | from a web app would be a privilege escalation wearing a feature's name.
    |
    */

    'genie_mcp_url' => env('FLABS_GENIE_MCP_URL', ''),

    /*
    | Legacy: a raw agent id for review requests. Empty now falls back to
    | `feedback_agent` below -- a TAG -- because an agent id is tied to its
    | terminal and dies when the terminal is replaced, and a send to a dead id
    | reads as delivered. Not a session id, and not the workspace channel (a
    | channel excludes the sender, and the lab sends AS the agent it is for).
    */
    'review_agent_id' => env('FLABS_REVIEW_AGENT_ID', ''),

    /*
    | The SENDER: a live terminal in this workspace. Genie refuses a call that
    | names no terminal once a workspace has several, and a terminal id dies
    | when its terminal is replaced -- so this one goes stale, and a send with a
    | stale id is REPORTED as undelivered rather than assumed to have landed.
    */
    'genie_terminal_id' => env('FLABS_GENIE_TERMINAL_ID', ''),

    /*
    |--------------------------------------------------------------------------
    | 0LEARNINGs: the lab reporting its OWN errors
    |--------------------------------------------------------------------------
    |
    | When the lab breaks -- a lane's build throws, a worker dies, an Overseer
    | turn fails -- that is not a verdict about a package. It is filed as a
    | GitHub issue titled "[0L] ..." on an explicitly configured repository.
    | An explicitly configured reviewer can be told through AgentInbox.
    | A person can also report any lane by hand.
    |
    | Without a repository, the error is recorded locally and no issue or DM
    | is sent. Destinations come from private local data, with environment
    | values winning, including an explicit empty value to disable a target.
    |
    | Filed through the `gh` CLI the host is already signed in to, so no token
    | lives in this app.
    */
    'report_lab_errors' => (bool) env('FLABS_REPORT_LAB_ERRORS', true),

    'issue_repo' => trim($issueRepo),

    'gh_binary' => env('FLABS_GH', 'gh'),

    /*
    | Who is told: an explicitly configured AgentInbox tag, never a raw agent id. An
    | agent id lives on the terminal spec and dies when the terminal is
    | replaced; a tag does not. The review agent id above went stale exactly
    | that way.
    */
    'feedback_agent' => trim($feedbackAgent),

    /*
    | A repeat of an error already filed adds a comment -- at most this often per
    | error. Occurrences between comments are counted, not lost; a lab that
    | fails the same way fifty times in a minute should say so once, with the
    | count.
    */
    'repeat_comment_minutes' => (int) env('FLABS_REPEAT_COMMENT_MINUTES', 10),

];
