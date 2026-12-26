<?php

declare(strict_types=1);

namespace App\Lab\Overseer;

use Illuminate\Support\Facades\DB;
use Prism\Harness\Contracts\ContextRecall;
use Prism\Harness\Contracts\EvictionSink;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;

/**
 * Where the Overseer's bounded window puts what falls out of it, and how it
 * gets it back.
 *
 * ## Both halves, or neither
 *
 * A bounded window with nowhere to evict TO is what the harness calls the worst
 * available configuration: the window is cheap and the agent is blind to its own
 * earlier work. So the sink and the recall are one class, bound in one call —
 * it is not possible to wire half of this and believe it is done.
 *
 * That failure is not hypothetical. Prism shipped exactly it: their sink and
 * recall were written months before, proven in probes, and the live agent ran
 * without either bound. They found it only when asked how their Overseer was
 * configured, and reported it before answering.
 *
 * ## Why truncation and not summarisation
 *
 * The harness's own config argues the case and cites the measurement:
 * summarisation-based compaction runs above 40% safety violations against
 * 25-30% for truncation, because constraints stated early are progressively
 * lost with nothing reporting it. A bounded window is free, predictable, and
 * cannot rewrite anything. For an agent whose entire job is holding a standard
 * steady across many trials, losing the standard quietly is the specific
 * failure to avoid.
 *
 * ## The recall is deliberately dumb
 *
 * It matches words, not meaning. A vector index here would be a second store to
 * keep in sync for a conversation that is bounded anyway, and the honest thing
 * to say is that this returns what it can find rather than what is most
 * relevant. When that stops being enough the fix is a real index, not a
 * cleverer LIKE.
 */
final class DatabaseMemory implements ContextRecall, EvictionSink
{
    public function store(array $messages, string $scope): void
    {
        $rows = [];

        foreach ($messages as $message) {
            $role = match (true) {
                $message instanceof UserMessage => 'user',
                $message instanceof AssistantMessage => 'assistant',
                default => 'other',
            };

            $body = match (true) {
                $message instanceof UserMessage => $message->text(),
                $message instanceof AssistantMessage => $message->content,
                default => '',
            };

            if (trim((string) $body) === '') {
                continue;
            }

            $rows[] = [
                'scope' => $scope,
                'role' => $role,
                'body' => (string) $body,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        if ($rows !== []) {
            DB::table('evicted_messages')->insert($rows);
        }
    }

    public function recall(string $query, string $scope, int $budget): string
    {
        // Words, not the whole phrase. A model asking "what did we decide about
        // number formats" would match nothing against a stored line, and an
        // empty recall reads to the agent as "it never happened".
        $terms = array_values(array_filter(
            preg_split('/\W+/', mb_strtolower($query)) ?: [],
            static fn (string $w): bool => mb_strlen($w) > 3,
        ));

        $rows = DB::table('evicted_messages')
            ->where('scope', $scope)
            ->when($terms !== [], function ($q) use ($terms) {
                return $q->where(function ($inner) use ($terms): void {
                    foreach ($terms as $term) {
                        $inner->orWhere('body', 'like', '%'.$term.'%');
                    }
                });
            })
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        if ($rows->isEmpty()) {
            return '';
        }

        // Roughly four characters to the token. An estimate, and named as one:
        // the budget exists so recall cannot re-expand the window compaction
        // just shrank, and overshooting it defeats the whole mechanism.
        $limit = max(200, $budget * 4);
        $out = '';

        foreach ($rows as $row) {
            $line = strtoupper($row->role).': '.$row->body."\n\n";

            if (mb_strlen($out) + mb_strlen($line) > $limit) {
                break;
            }

            $out .= $line;
        }

        return rtrim($out);
    }
}
