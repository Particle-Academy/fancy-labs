<?php

declare(strict_types=1);

namespace App\Lab\ChatPython;

final class ChatBrief
{
    public static function get(): array
    {
        return ['slug' => ChatRunner::REFERENCE, 'title' => 'Python chat: a streamed turn, approvals, a stop and reload from storage',
            'brief' => 'Install the selected fancy-chat-py commit in an isolated Python environment. A real loopback HTTP app serves ChatApp with a scripted agent and the SQLite store. One turn streams its reply: the first words must reach the person while the agent is still working, and the agent only goes on once they have. Three turns ask to send a letter. Nothing is sent while the person decides; the granted one is sent once, by the person who decided, and a second decision is refused; the refused one is never sent and the agent is told; the one decided after its time is refused as expired and ends its turn. Two turns are stopped while they run: one agent stops, the other cannot say and goes on talking, and nothing it says afterwards is kept. A person who is not signed in and a person without access are refused. The app is then closed and a new one opened on the same file: every thread must read exactly as before, and the next turn continues the same thread. Save actual HTTP observations and own-code execution at the selected commit, stop the owned hosts and fail on partial output or non-zero exit. No model calls or external service.',
            'structural' => 'Independent expected values judge every status, the streamed events, each approval, what was sent, both stops and the reloaded threads. Exact selected artifact and environment, original receipts and measured own functions are required for commit credit.',
            'semantic' => ''];
    }
}
