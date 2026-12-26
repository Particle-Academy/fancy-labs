<?php

declare(strict_types=1);

namespace App\Lab\Overseer;

use App\Lab\Feedback\LabBuildError;
use App\Lab\LabHarnessSessions;
use Illuminate\Support\Facades\DB;
use Prism\Harness\AgentRuntime;
use Prism\Prism\ValueObjects\Media\Image;
use Throwable;

/**
 * Pasted inspiration, turned into words the builders can actually use.
 *
 * ## The boundary this class exists to enforce
 *
 * A person pastes a screenshot of a document they admire. The Overseer looks at
 * it and writes down what makes it good. **That description goes into the
 * brief; the image does not.**
 *
 * That is deliberate and it is the honest test. An agent building a document in
 * production is handed a brief, not a mood board — so a lab that quietly passes
 * the picture through would be measuring a capability the real thing never has,
 * and every verdict it produced would be optimistic by an unknown margin.
 *
 * It also isolates the failure. If the builders produce something that misses,
 * there are exactly two candidates: the description was poor, or the writer
 * could not express what the description asked for. Both are visible, because
 * the image and its description sit side by side on the approval page.
 *
 * ## Why the description is a separate call, not a chat turn
 *
 * Harness carries the image as additional content in a separate scoped run.
 * Describing remains a discrete, recorded operation with its own row and cost,
 * rather than something buried in the Overseer's conversation. The description
 * is in the trust path, so it should be as inspectable as the brief it feeds.
 */
final class ReferenceImages
{
    /**
     * What the describer is asked for.
     *
     * It asks for the QUALITIES, not the content. A description that says "a
     * revenue table for Q3" hands the builder someone else's data; one that says
     * "a banded table with right-aligned currency and a rule under the header"
     * hands it the craft, which is the thing under test.
     */
    private const PROMPT = <<<'TXT'
    You are looking at a document someone admires and wants a new document to feel like.

    Describe ONLY its visual and structural craft, in concrete terms an agent could
    act on without ever seeing this image:

    - layout and hierarchy: how the eye is led, what is emphasised and how
    - typography: weights, relative sizes, casing, alignment
    - colour: where colour is used and where it deliberately is not
    - tables, charts and rules: banding, borders, alignment of figures, spacing
    - the overall impression in one sentence — what makes it look considered

    Do NOT describe the subject matter, the specific data, the company, or any
    names. Someone will build a DIFFERENT document that should feel like this one.
    Write plain prose, no preamble.
    TXT;

    /** The image types a reference may be, by the extension each is stored under. */
    public const MIME_TYPES = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
    ];

    /** The largest image a reference may be, decoded. */
    public const MAX_BYTES = 5 * 1024 * 1024;

    /**
     * The sniffed type of an acceptable reference; throws for anything else.
     *
     * The bytes arrive base64 from the browser, and the TYPE IS SNIFFED from
     * them rather than taken from the request: a client can label anything
     * `image/png`.
     */
    public function check(string $bytes): string
    {
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: '';

        if (! array_key_exists($mime, self::MIME_TYPES)) {
            throw new \InvalidArgumentException('A reference must be a PNG, JPEG, WebP or GIF image.');
        }

        if (strlen($bytes) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('A reference image must be 5 MB or smaller.');
        }

        return $mime;
    }

    /**
     * Store a pasted image, WITHOUT describing it.
     *
     * Describing is a model call, and it used to happen here, inside the web
     * request that uploaded the image — so pressing send held the only PHP
     * worker for several seconds, the person's own message did not appear, and
     * the chat looked dead. The description now happens in the queued turn,
     * where it is posted to the chat as a message of its own.
     */
    public function store(string $bytes): int
    {
        $mime = $this->check($bytes);

        $dir = storage_path('app/overseer-refs');

        if (! is_dir($dir)) {
            mkdir($dir, 0o775, true);
        }

        $path = $dir.DIRECTORY_SEPARATOR.'ref-'.date('Ymd-His').'-'.bin2hex(random_bytes(4)).'.'.self::MIME_TYPES[$mime];
        file_put_contents($path, $bytes);

        return DB::table('overseer_references')->insertGetId([
            'path' => $path,
            'mime' => $mime,
            'bytes' => strlen($bytes),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Describe one reference, recording a failure rather than throwing.
     *
     * A describer that cannot be reached is an OPEN QUESTION, not an empty
     * description — writing '' would let a draft silently fold nothing into a
     * brief and read as though the image had contributed.
     */
    public function describe(int $id): void
    {
        $row = DB::table('overseer_references')->find($id);

        if ($row === null) {
            return;
        }

        try {
            // Harness accepts owned bytes rather than paths. Recheck the
            // bounded file at use time; the upload may have been replaced.
            $bytes = file_get_contents($row->path, false, null, 0, self::MAX_BYTES + 1);
            if ($bytes === false || $bytes === '' || strlen($bytes) > self::MAX_BYTES
                || (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) !== $row->mime) {
                throw new \RuntimeException('The stored reference image is unavailable or invalid.');
            }
            [$session, $context] = app(LabHarnessSessions::class)->open(
                'reference_describer', (string) config('lab.overseer_vision_model', 'claude-opus-5'),
                'reference-'.$id, 'reference-'.$id,
            );
            $response = app(AgentRuntime::class)->send($session, self::PROMPT, toolNames: [], context: $context, additionalContent: [Image::fromRawContent($bytes, $row->mime)]);
            LabBuildError::assertProviderFinished($response->response->finishReason, $context->budget->maxOutputTokensPerCall, $response->response->additionalContent['stop_reason'] ?? null);

            DB::table('overseer_references')->where('id', $id)->update([
                'description' => trim($response->text()),
                'description_error' => null,
                'updated_at' => now(),
            ]);
        } catch (Throwable $e) {
            DB::table('overseer_references')->where('id', $id)->update([
                'description' => null,
                'description_error' => $e::class.': '.$e->getMessage(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * The text a brief folds in, LABELLED as second-hand.
     *
     * The builder is told it is reading a description of something it cannot
     * see. Without that framing an agent treats the words as the brief's own
     * requirements and reports back on details it was never shown.
     *
     * @param  list<int>  $ids
     */
    public static function briefAddendum(array $ids): string
    {
        if ($ids === []) {
            return '';
        }

        $described = DB::table('overseer_references')
            ->whereIn('id', $ids)
            ->whereNotNull('description')
            ->pluck('description')
            ->all();

        if ($described === []) {
            return '';
        }

        return "\n\nVISUAL REFERENCE — a description of a document that was shown to the"
            ."\nperson who wrote this brief, but NOT to you. Match the craft it describes,"
            ."\nnot its subject matter:\n\n".implode("\n\n---\n\n", $described);
    }
}
