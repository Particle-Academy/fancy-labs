<?php

declare(strict_types=1);

namespace App\Lab\Docs;

use App\Lab\Lanes\DocRuntime;
use App\Lab\Lanes\LaneRuntime;
use App\Lab\Lanes\PhpDocRuntime;
use App\Lab\Lanes\RuntimeExecutors;
use DarkSlide\Agent as DarkSlide;
use Prism\Prism\Facades\Tool as ToolFactory;
use Prism\Prism\Tool;
use RuntimeException;
use Throwable;

/**
 * How the lab's agent gets hold of the document writers.
 *
 * ## Why this is not the MCP path, and says so
 *
 * `FlowTools` prefers a real MCP round trip because `fancy-flow-mcp` IS an MCP
 * server — there is a transport to exercise. **The three document writers are
 * libraries.** They ship no server, so there is no wire to test and pretending
 * otherwise would be theatre.
 *
 * What they DO ship is the thing this lab needs: `Schema::jsonSchema()`, whose
 * own docblock says "pass to LLM tool registration so the model gets typed field
 * hints up front". So the tool schema handed to the agent is not written here
 * and is not a paraphrase — it is the artifact each package publishes for this
 * purpose, byte for byte. If that schema is wrong or thin, the agent will fail
 * on it, and that failure is a true finding about the package rather than about
 * the lab's transcription of it.
 *
 * That property is the point, and it is why {@see self::schemaFor()} does no
 * massaging. A lab that "helps" the schema along is measuring its own help.
 *
 * ## The tool WRITES, and the lab keeps the bytes
 *
 * Each tool takes a document schema, writes a real file, and returns only a
 * receipt — the path and the byte count. The agent never gets the artifact back,
 * deliberately: a builder that can read its own output starts iterating against
 * the checker instead of against the brief, and the lab stops measuring whether
 * the tools are usable in one pass.
 */
final class DocTools
{
    /** The kinds of document this lab knows how to ask for. */
    public const KIND_WORKBOOK = 'workbook';

    public const KIND_DECK = 'deck';

    public const KIND_DOCUMENT = 'document';

    /**
     * Every kind a documents test may name: one per writer this lab wraps.
     *
     * This is the writers' list, not the tests'. It used to be derived from the
     * three briefs written in code, which made "a kind a test may use" depend on
     * which briefs happened to exist -- circular, and wrong the day a writer
     * gains a kind before anyone writes a brief for it.
     */
    public const KINDS = [self::KIND_WORKBOOK, self::KIND_DECK, self::KIND_DOCUMENT];

    /** A long list of findings reads as noise; the first dozen carry the fix. */
    private const MAX_LAYOUT_WARNINGS = 12;

    /**
     * @param  DocRuntime|null  $runtime  which implementation of the writers does
     *                                    the work. Null is the current lane's
     *                                    runtime, which outside a lane is PHP.
     */
    public function __construct(
        private readonly Artifacts $artifacts,
        private readonly ?DocRuntime $runtime = null,
    ) {}

    /** The runtime this set of tools writes through. */
    public function runtime(): DocRuntime
    {
        return $this->runtime ?? RuntimeExecutors::documents(LaneRuntime::current()->name);
    }

    /**
     * The schema THIS runtime's package publishes, checked for emptiness.
     *
     * A Node lane is shown the Node port's schema and writes with the Node
     * writer. A lane that showed one package's contract and wrote with another's
     * would be measuring neither.
     *
     * @return array<string, mixed>
     */
    public function schema(string $kind): array
    {
        $schema = $this->runtime()->schema($kind);

        if ($schema === []) {
            throw new RuntimeException(
                $this->runtime()->package($kind)['name'].' returned an empty tool schema. The lab cannot ask an '
                .'agent to use a contract it was never shown.'
            );
        }

        return $schema;
    }

    /**
     * The tools for one document kind.
     *
     * Only the relevant writer is handed over. Offering all three would let a
     * brief about a spreadsheet be answered with a slide deck, and the semantic
     * reviewer would then be judging a choice the lab never meant to test.
     *
     * @return list<Tool>
     */
    public function forKind(string $kind): array
    {
        return [$this->writerFor($kind)];
    }

    /**
     * The schema a package publishes for LLM tool registration.
     *
     * @return array<string, mixed>
     */
    public static function schemaFor(string $kind): array
    {
        // The PHP packages' schemas. Three siblings, three different accessors
        // (see PhpDocRuntime::schema): `holy-sheet` publishes
        // `Agent::toolDefinition()`, the other two `Schema::jsonSchema()`.
        //
        // That asymmetry is not cosmetic — it is what made this wrong once. This
        // method called `HolySheet\Schema\Schema::jsonSchema()`, a class that
        // does not exist, so `describe_workbook_schema` threw every time it was
        // called and the agent built a workbook having never seen the schema.
        $schema = (new PhpDocRuntime)->schema($kind);

        // An EMPTY schema is a failure, not an answer. `toolDefinition()`
        // returns `[]` when its file is missing rather than raising, so without
        // this the agent would be handed `{}` — no hints, no error, and a
        // verdict that reads as the package's fault.
        if ($schema === []) {
            throw new RuntimeException(
                DocTools::packageFor($kind).' returned an empty tool schema. The lab cannot ask an '
                .'agent to use a contract it was never shown.'
            );
        }

        return $schema;
    }

    /** The file extension each kind writes. */
    public static function extensionFor(string $kind): string
    {
        return match ($kind) {
            self::KIND_WORKBOOK => 'xlsx',
            self::KIND_DECK => 'pptx',
            self::KIND_DOCUMENT => 'docx',
        };
    }

    /** The package that owns a kind, for the report. */
    public static function packageFor(string $kind): string
    {
        return match ($kind) {
            self::KIND_WORKBOOK => 'particle-academy/holy-sheet',
            self::KIND_DECK => 'particle-academy/dark-slide',
            self::KIND_DOCUMENT => 'particle-academy/last-word',
        };
    }

    /**
     * A tool that hands the agent the package's own JSON Schema.
     *
     * The alternative is stuffing the whole schema into the system prompt of
     * every run, which is both wasteful and a lie about how a consumer works:
     * a real integration registers the schema as a tool definition and lets the
     * model ask. If asking for it is awkward, that is a finding.
     */
    public function describeFor(string $kind): Tool
    {
        $package = $this->runtime()->name() === 'php' ? self::packageFor($kind) : $this->runtime()->package($kind)['name'];

        return ToolFactory::as('describe_'.$kind.'_schema')
            ->for('The JSON Schema for a '.$kind.', published by '.$package.' itself.')
            ->using(fn (): string => json_encode($this->schema($kind), JSON_THROW_ON_ERROR));
    }

    private function writerFor(string $kind): Tool
    {
        $extension = self::extensionFor($kind);

        return ToolFactory::as('write_'.$kind)
            ->for($this->description($kind))
            // An OPEN object, with the real shape delivered by
            // `describe_<kind>_schema` rather than declared here.
            //
            // Prism's tool builder types parameters with its own `Schema`
            // objects, which cannot express an arbitrary published JSON Schema —
            // and each of these packages publishes one, deliberately, for
            // exactly this purpose. Transcribing it into Prism's builder would
            // hand the agent the LAB'S paraphrase of the contract instead of the
            // package's own, and a paraphrase that drifts is worse than no
            // schema at all: it would fail runs for disagreeing with a copy
            // nobody maintains.
            //
            // So the parameter says "an object" and the describe tool hands over
            // the package's artifact verbatim. Whether asking for it is
            // ergonomic is itself something the lab is measuring.
            ->withObjectParameter(
                'schema',
                'The document, as the package\'s own JSON Schema describes it. '
                .'Call `describe_'.$kind.'_schema` first if you have not seen it.',
                properties: [],
                requiredFields: [],
                allowAdditionalProperties: true,
            )
            ->using(function (array $schema) use ($kind, $extension): string {
                // `validate` before `write` on purpose. Both would refuse an
                // invalid document, but only `validate` can hand the agent the
                // PATH and the HINT for each error — and whether it does that
                // usefully is one of the things this lab is measuring.
                try {
                    $errors = $this->runtime()->validate($kind, $schema);

                    if ($errors !== []) {
                        return json_encode([
                            'written' => false,
                            'errors' => $errors,
                        ], JSON_THROW_ON_ERROR);
                    }

                    $path = $this->artifacts->pathFor($kind, $extension);
                    $errors = $this->runtime()->write($kind, $schema, $path);

                    if ($errors !== [] || ! is_file($path)) {
                        return json_encode([
                            'written' => false,
                            'errors' => $errors !== [] ? $errors : [['path' => '', 'message' => 'The writer reported success and no file exists.']],
                        ], JSON_THROW_ON_ERROR);
                    }

                    $this->artifacts->record($kind, $path, $schema);

                    // Layout warnings, when the experiment asks for them: dark-slide's
                    // Agent::lint (shipped 0.16.0, from the lab prototype). Only on
                    // the first two writes: a check that keeps firing must not be
                    // able to spend the agent's budget on rewrites.
                    $warnings = $kind === self::KIND_DECK && config('lab.deck_lint') === true && $this->artifacts->count() <= 2
                        ? array_slice(DarkSlide::lint($schema), 0, self::MAX_LAYOUT_WARNINGS)
                        : [];

                    // A receipt, not the document. See the class docblock.
                    return json_encode($warnings === []
                        ? ['written' => true, 'bytes' => filesize($path) ?: 0]
                        : [
                            'written' => true,
                            'bytes' => filesize($path) ?: 0,
                            'layout_warnings' => $warnings,
                            'next' => 'The deck was written, but these layout problems will show on the slides. Fix every one and call write_deck again with the whole deck.',
                        ], JSON_THROW_ON_ERROR);
                } catch (Throwable $e) {
                    return json_encode([
                        'written' => false,
                        'errors' => [['path' => '', 'message' => $e->getMessage()]],
                    ], JSON_THROW_ON_ERROR);
                }
            });
    }

    private function description(string $kind): string
    {
        return match ($kind) {
            self::KIND_WORKBOOK => 'Write an .xlsx workbook from a holy-sheet schema.',
            self::KIND_DECK => 'Write a .pptx deck from a dark-slide deck schema.',
            self::KIND_DOCUMENT => 'Write a .docx document from a last-word doc schema.',
        };
    }
}
