<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tests move into the labs that run them.
 *
 * The Overseer wrote drafts to `overseer_drafts` and a page of its own, and the
 * Flow lab wrote sentence-drafted scenarios to JSON files. Neither reached the
 * other lab, and the Overseer's never reached either. One table now holds every
 * test a person or the Overseer writes, and each lab lists its own.
 *
 * Existing rows are MOVED, not dropped. Documents drafts keep their ids so the
 * runs already recorded against them stay attached. The digest is recomputed
 * over the new canonical form, which now names the lab; the algorithm is
 * `App\Lab\Tests\TestSpec::canonical()`, repeated here so this migration does not
 * change meaning if that class does.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lab_tests', function (Blueprint $table): void {
            $table->id();
            $table->string('lab');
            $table->string('title');
            // documents: workbook | deck | document. flow: null.
            $table->string('kind')->nullable();
            $table->text('brief');
            $table->text('structural');
            $table->text('semantic');
            $table->json('must_use_kinds')->nullable();
            $table->boolean('expects_pause')->default(false);
            $table->json('reference_ids')->nullable();

            $table->string('status')->default('draft');
            $table->unsignedInteger('revision')->default(1);
            $table->string('digest', 64);
            $table->foreignId('supersedes_id')->nullable();

            // Who wrote it: the Overseer, or a person on a lab page.
            $table->string('author')->default('overseer');

            $table->timestamp('approval_requested_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->index(['lab', 'status']);
        });

        if (Schema::hasTable('overseer_drafts')) {
            foreach (DB::table('overseer_drafts')->orderBy('id')->get() as $draft) {
                $referenceIds = json_decode((string) ($draft->reference_ids ?? '[]'), true) ?: [];

                DB::table('lab_tests')->insert([
                    'id' => $draft->id,
                    'lab' => 'documents',
                    'title' => $draft->title,
                    'kind' => $draft->kind,
                    'brief' => $draft->brief,
                    'structural' => $draft->structural,
                    'semantic' => $draft->semantic,
                    'must_use_kinds' => '[]',
                    'expects_pause' => false,
                    'reference_ids' => json_encode(array_values($referenceIds)),
                    'status' => $draft->status,
                    'revision' => $draft->revision,
                    'digest' => $this->digest('documents', $draft->title, $draft->kind, $draft->brief, $draft->structural, $draft->semantic, [], false, $referenceIds),
                    'supersedes_id' => $draft->supersedes_id,
                    'author' => 'overseer',
                    'approved_at' => $draft->approved_at,
                    'created_at' => $draft->created_at,
                    'updated_at' => $draft->updated_at,
                ]);
            }

            Schema::drop('overseer_drafts');
        }

        if (Schema::hasColumn('doc_runs', 'draft_id')) {
            Schema::table('doc_runs', function (Blueprint $table): void {
                $table->renameColumn('draft_id', 'test_id');
            });

            foreach (DB::table('doc_runs')->where('brief_key', 'like', 'draft-%')->get() as $run) {
                DB::table('doc_runs')->where('id', $run->id)->update([
                    'brief_key' => 'test-'.substr((string) $run->brief_key, 6),
                ]);
            }
        }

        $this->importFlowDrafts();
    }

    public function down(): void
    {
        if (Schema::hasColumn('doc_runs', 'test_id')) {
            Schema::table('doc_runs', function (Blueprint $table): void {
                $table->renameColumn('test_id', 'draft_id');
            });

            foreach (DB::table('doc_runs')->where('brief_key', 'like', 'test-%')->get() as $run) {
                DB::table('doc_runs')->where('id', $run->id)->update([
                    'brief_key' => 'draft-'.substr((string) $run->brief_key, 5),
                ]);
            }
        }

        Schema::create('overseer_drafts', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->string('kind');
            $table->text('brief');
            $table->text('structural');
            $table->text('semantic');
            $table->json('reference_ids')->nullable();
            $table->string('status')->default('draft');
            $table->unsignedInteger('revision')->default(1);
            $table->string('digest', 64);
            $table->foreignId('supersedes_id')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });

        foreach (DB::table('lab_tests')->where('lab', 'documents')->orderBy('id')->get() as $test) {
            DB::table('overseer_drafts')->insert([
                'id' => $test->id,
                'title' => $test->title,
                'kind' => $test->kind,
                'brief' => $test->brief,
                'structural' => $test->structural,
                'semantic' => $test->semantic,
                'reference_ids' => $test->reference_ids,
                'status' => $test->status === 'awaiting_approval' ? 'draft' : $test->status,
                'revision' => $test->revision,
                'digest' => $test->digest,
                'supersedes_id' => $test->supersedes_id,
                'approved_at' => $test->approved_at,
                'created_at' => $test->created_at,
                'updated_at' => $test->updated_at,
            ]);
        }

        Schema::dropIfExists('lab_tests');
    }

    /**
     * The Flow lab's sentence-drafted scenarios, which lived as JSON files.
     *
     * Imported as drafts written by a person, because that is what they were: a
     * sentence typed on the Flow page, expanded by a model, never agreed. The
     * files move to `imported/` rather than being deleted, so nothing a person
     * wrote disappears in a migration.
     */
    private function importFlowDrafts(): void
    {
        // A test database is migrated on every run. Importing here would move a
        // developer's real files the first time the suite ran.
        if (app()->runningUnitTests()) {
            return;
        }

        $dir = base_path('.ai/scenarios');

        foreach (glob($dir.'/*.json') ?: [] as $file) {
            $raw = json_decode((string) file_get_contents($file), true);

            if (! is_array($raw) || ! isset($raw['title'], $raw['brief'])) {
                continue;
            }

            $kinds = array_values(array_map('strval', $raw['mustUseKinds'] ?? []));
            $pause = (bool) ($raw['expectsPause'] ?? false);

            DB::table('lab_tests')->insert([
                'lab' => 'flow',
                'title' => (string) $raw['title'],
                'kind' => null,
                'brief' => (string) $raw['brief'],
                'structural' => (string) ($raw['structural'] ?? ''),
                'semantic' => (string) ($raw['semantic'] ?? ''),
                'must_use_kinds' => json_encode($kinds),
                'expects_pause' => $pause,
                'reference_ids' => '[]',
                'status' => 'draft',
                'revision' => 1,
                'digest' => $this->digest('flow', (string) $raw['title'], null, (string) $raw['brief'], (string) ($raw['structural'] ?? ''), (string) ($raw['semantic'] ?? ''), $kinds, $pause, []),
                'author' => 'operator',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if (! is_dir($dir.'/imported')) {
                mkdir($dir.'/imported', 0o775, true);
            }

            rename($file, $dir.'/imported/'.basename($file));
        }
    }

    /**
     * @param  list<string>  $kinds
     * @param  list<int>  $referenceIds
     */
    private function digest(string $lab, string $title, ?string $kind, string $brief, string $structural, string $semantic, array $kinds, bool $pause, array $referenceIds): string
    {
        $ids = array_map('intval', $referenceIds);
        sort($ids);
        sort($kinds);

        $spec = [
            'brief' => $brief,
            'expects_pause' => $pause,
            'kind' => $kind,
            'lab' => $lab,
            'must_use_kinds' => $kinds,
            'reference_ids' => $ids,
            'semantic' => $semantic,
            'structural' => $structural,
            'title' => $title,
        ];

        ksort($spec);

        return hash('sha256', json_encode($spec, JSON_THROW_ON_ERROR));
    }
};
