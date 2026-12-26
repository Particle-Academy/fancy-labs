<?php

declare(strict_types=1);

namespace App\Lab\Feedback;

/**
 * What makes two lab errors "the same error".
 *
 * The same failure repeats with different noise: a SQL statement carrying that
 * lane's prompt, a run id, a timestamp, a path, a number of milliseconds. Keyed
 * on the raw message, a database lock hit by fifty lanes would be fifty issues.
 * Keyed on the source and exception class alone, every QueryException would be
 * one issue. So the message is kept and its noise is replaced.
 *
 * A MANUAL report is keyed on the lane it reports, and on nothing else. The
 * button carries no words, so a second press of it on the same lane says
 * nothing the first did not: it finds the issue already filed rather than
 * filing the same results twice.
 */
final class Fingerprint
{
    public static function of(LabError $error): string
    {
        if ($error->source === LabError::SOURCE_MANUAL) {
            return hash('sha256', 'manual|'.($error->context['lane_id'] ?? '').'|'.($error->context['turn_id'] ?? ''));
        }

        return hash('sha256', implode('|', [
            $error->source,
            $error->exceptionClass ?? '',
            self::normalise($error->message),
        ]));
    }

    /**
     * The message as it reads in an issue title: the error, without the SQL
     * statement and its values that a QueryException appends.
     */
    public static function normaliseForTitle(string $message): string
    {
        $text = (string) preg_replace('/\s*\(Connection: .*$/s', '', $message);
        $text = (string) preg_replace('/\s*\(SQL: .*$/s', '', $text);

        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    /** The message with what varies between occurrences taken out. */
    public static function normalise(string $message): string
    {
        $text = $message;

        // Laravel's QueryException appends "(Connection: sqlite, Database: <path>, SQL: <statement with values>)".
        // The statement carries the lane's data; the error is what precedes it.
        $text = (string) preg_replace('/\s*\(Connection: .*$/s', '', $text);
        $text = (string) preg_replace('/\s*\(SQL: .*$/s', '', $text);

        $text = (string) preg_replace('/"(?:[^"\\\\]|\\\\.)*"/', '"…"', $text);
        $text = (string) preg_replace("/'(?:[^'\\\\]|\\\\.)*'/", "'…'", $text);
        $text = (string) preg_replace('#[A-Za-z]:[\\\\/][^\s,;)]+|(?<![\w.])/[\w.\-/]+#', '<path>', $text);
        $text = (string) preg_replace('/\b[0-9a-f]{8,}\b/i', '<id>', $text);
        $text = (string) preg_replace('/\d+(\.\d+)?/', '<n>', $text);
        $text = (string) preg_replace('/\s+/', ' ', $text);

        return trim($text);
    }
}
