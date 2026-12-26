<?php

declare(strict_types=1);

use App\Jobs\RunLaneJob;
use App\Lab\Feedback\LaneResults;
use App\Lab\Lanes\LabRuns;
use App\Lab\Sites\PublishedSiteGuide;
use App\Lab\Sites\SiteGuideSource;
use App\Lab\Sites\SiteGuideVersion;
use App\Lab\Sites\SiteModelGateway;
use App\Lab\Sites\SitePageCapture;
use App\Lab\Tests\LabTests;
use Charlotte\Laravel\RunTurn;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeSiteModels;
use Tests\Support\SiteCaptureFixtures;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/*
| A pre-release fancy-cms in the sites lanes. Until 2026-11-12 a snapshot
| refused anything but a released version, so fancy-cms's own charlotte-website
| tests could only run AFTER its release, and the release could never be
| certified. A candidate is now a valid snapshot when, and only when,
| lab:install-candidate recorded that exact commit; it carries the commit and
| source the installer recorded, and it is marked as a candidate everywhere
| the run is shown. A released version is untouched, byte for byte.
*/

const CANDIDATE_SHA = '9af5928aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

function instruments(): array
{
    return ['harness' => ['name' => 'particle-academy/prism-harness', 'version' => '0.2.2', 'reference' => str_repeat('c', 40)], 'instrument_hash' => str_repeat('d', 64)];
}

function installRecord(array $overrides = []): array
{
    return ['fancy-cms' => [
        'ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-cms', 'commit' => CANDIDATE_SHA,
        'original' => '^0.8.1', 'source' => 'github', 'branch' => 'main', 'as' => '0.9.0', ...$overrides,
    ]];
}

test('a released version is exactly what it was before candidates existed', function () {
    $released = SiteGuideVersion::installed('A guide.', '0.9.0', str_repeat('a', 40), instruments(), []);

    // Pinned from the code before this change: same input, same bytes, same hash.
    expect($released->stackHash)->toBe('dcfcce2057c35c5dd8864dbc02c0e76e61373f6b3e5eb0cb161eaf7705f0bccb')
        ->and($released->candidate)->toBeNull()
        ->and($released->isCandidate())->toBeFalse()
        ->and($released->stack['writer'])->toBe(['name' => 'particle-academy/fancy-cms', 'version' => '0.9.0', 'reference' => str_repeat('a', 40)])
        ->and(new SiteGuideVersion('A guide.', '0.9.0', str_repeat('a', 40), instruments()))->toEqual($released);
});

test('a released version stays a release even when an unrelated candidate is recorded', function () {
    $released = SiteGuideVersion::installed('A guide.', '0.9.0', str_repeat('a', 40), instruments(), installRecord());

    expect($released->candidate)->toBeNull()
        ->and($released->stackHash)->toBe('dcfcce2057c35c5dd8864dbc02c0e76e61373f6b3e5eb0cb161eaf7705f0bccb');
});

test('the commit lab:install-candidate recorded is a candidate snapshot, with its commit and source', function () {
    $candidate = SiteGuideVersion::installed('A guide.', 'dev-main', CANDIDATE_SHA, instruments(), installRecord());

    expect($candidate->isCandidate())->toBeTrue()
        ->and($candidate->version)->toBe('dev-main')
        ->and($candidate->reference)->toBe(CANDIDATE_SHA)
        ->and($candidate->candidate)->toBe(['repo' => 'fancy-cms', 'commit' => CANDIDATE_SHA, 'source' => 'github', 'branch' => 'main', 'stands_in_for' => '0.9.0'])
        ->and($candidate->stack['writer'])->toBe([
            'name' => 'particle-academy/fancy-cms', 'version' => 'dev-main', 'reference' => CANDIDATE_SHA,
            'candidate' => ['repo' => 'fancy-cms', 'commit' => CANDIDATE_SHA, 'source' => 'github', 'branch' => 'main', 'stands_in_for' => '0.9.0'],
        ]);
});

test('a candidate and a release of the same commit never share a stack hash', function () {
    $candidate = SiteGuideVersion::installed('A guide.', '0.9.0', CANDIDATE_SHA, instruments(), installRecord());
    $released = new SiteGuideVersion('A guide.', '0.9.0', CANDIDATE_SHA, instruments());

    expect($candidate->isCandidate())->toBeTrue()
        ->and($candidate->stackHash)->not->toBe($released->stackHash);
});

test('a record from before source and branch were kept still reads as a GitHub candidate', function () {
    $record = installRecord();
    unset($record['fancy-cms']['source'], $record['fancy-cms']['branch'], $record['fancy-cms']['as']);
    $candidate = SiteGuideVersion::installed('A guide.', 'dev-main', CANDIDATE_SHA, instruments(), $record);

    expect($candidate->candidate)->toBe(['repo' => 'fancy-cms', 'commit' => CANDIDATE_SHA, 'source' => 'github', 'branch' => null, 'stands_in_for' => null]);
});

test('a development version is still refused unless the installer recorded that exact commit', function (array $state) {
    expect(fn () => SiteGuideVersion::installed('A guide.', 'dev-main', CANDIDATE_SHA, instruments(), $state))
        ->toThrow(InvalidArgumentException::class, 'released package version');
})->with([
    'no candidate recorded' => [[]],
    'a different commit recorded' => [installRecord(['commit' => str_repeat('b', 40)])],
    'a different package recorded' => [['charlotte' => installRecord()['fancy-cms']]],
    'a record naming another package' => [installRecord(['name' => 'particle-academy/charlotte'])],
    'a commit that is not a full sha' => [installRecord(['commit' => '9af5928'])],
]);

test('a candidate must name a full commit equal to its reference and a source', function (array $candidate) {
    expect(fn () => new SiteGuideVersion('A guide.', 'dev-main', CANDIDATE_SHA, instruments(), $candidate))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'commit differs from the reference' => [['repo' => 'fancy-cms', 'commit' => str_repeat('b', 40), 'source' => 'github', 'branch' => 'main', 'stands_in_for' => null]],
    'no source' => [['repo' => 'fancy-cms', 'commit' => CANDIDATE_SHA, 'source' => '', 'branch' => 'main', 'stands_in_for' => null]],
    'another repo' => [['repo' => 'charlotte', 'commit' => CANDIDATE_SHA, 'source' => 'github', 'branch' => 'main', 'stands_in_for' => null]],
]);

test('the installed snapshot reads the installer state, and a release is unaffected by it', function () {
    $file = storage_path('framework/testing/lab-candidates-'.bin2hex(random_bytes(4)).'.json');
    config(['lab.certify.candidates' => $file]);
    try {
        file_put_contents($file, json_encode(installRecord()));
        $snapshot = $this->app->make(PublishedSiteGuide::class)->current();

        // The lab's own vendor holds a release, so the recorded (different) commit is ignored.
        expect($snapshot->isCandidate())->toBeFalse()
            ->and($snapshot->stack['writer'])->not->toHaveKey('candidate');
    } finally {
        @unlink($file);
    }
});

describe('a candidate lane', function () {
    beforeEach(function () {
        Queue::fake()->except([RunTurn::class]);
        Storage::fake('local');
        Http::preventStrayRequests();
        config(['lab.site_reviewer_model' => 'claude-sonnet-5-5']);
        $this->app->instance(SiteModelGateway::class, new FakeSiteModels);
        $this->app->instance(SitePageCapture::class, new class implements SitePageCapture
        {
            public function capture(int $laneId): array
            {
                return SiteCaptureFixtures::pages(false);
            }
        });
        $actual = $this->app->make(PublishedSiteGuide::class)->current();
        $fixture = SiteGuideVersion::installed($actual->guide, 'dev-main', CANDIDATE_SHA,
            array_diff_key($actual->stack, array_flip(['runtime', 'writer', 'guide_hash'])), installRecord());
        $this->app->instance(SiteGuideSource::class, new class($fixture) implements SiteGuideSource
        {
            public function __construct(private SiteGuideVersion $version) {}

            public function current(): SiteGuideVersion
            {
                return $this->version;
            }
        });
        $row = (new LabTests)->findBySlug('saas-landing-site');
        $run = (new LabRuns)->adhoc($row['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'premium']], reviewPolicy: 'checks');
        $this->runId = $run['id'];
        $this->laneId = $run['lanes'][0]['id'];
        (new RunLaneJob($this->laneId))->handle();
    });

    test('runs instead of refusing, and records the candidate in its stack and report', function () {
        $lane = (new LabRuns)->find($this->runId)['lanes'][0];

        expect($lane['report']['site']['not_judged_because'])->toBe('Checks and captures only; model review was not requested.')
            ->and($lane['report']['structural']['outcome'])->toBe('pass')
            ->and($lane['stack']['writer']['candidate']['commit'])->toBe(CANDIDATE_SHA)
            ->and($lane['report']['candidate'])->toBe(['repo' => 'fancy-cms', 'commit' => CANDIDATE_SHA, 'source' => 'github', 'branch' => 'main', 'stands_in_for' => '0.9.0']);
    });

    test('says so in the CLI report', function () {
        $text = (string) LaneResults::report($this->laneId)?->results;

        expect($text)->toContain('CANDIDATE particle-academy/fancy-cms at '.CANDIDATE_SHA.' from github (main), standing in for 0.9.0');
    });
});
