<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Raster evidence, under the same lab access policy as document artifacts. */
final class SiteCaptureController extends Controller
{
    public function show(int $laneId, int $width): BinaryFileResponse
    {
        abort_unless(in_array($width, [375, 768, 1280], true), 404);
        abort_unless(DB::table('site_pages')->where('lane_id', $laneId)->whereNotNull('finished_revision')->exists(), 404);
        $path = 'site-captures/lane-'.$laneId.'/'.$width.'.png';
        abort_unless(Storage::disk('local')->exists($path), 404);

        return response()->file(Storage::disk('local')->path($path), [
            'Content-Type' => 'image/png', 'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox", 'Cache-Control' => 'private, no-store',
        ]);
    }
}
