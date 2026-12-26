<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Lab\Sites\SiteAssets;
use App\Lab\Sites\SiteRefused;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;

final class SiteAssetController extends Controller
{
    public function show(string $set, string $file, SiteAssets $assets): Response
    {
        try {
            $record = $assets->byHash($set)->file($file);
            abort_if($record === null, 404);
            $path = Storage::disk('local')->path('site-assets/'.$record['file']);
            // Return the bounded buffer whose hash/MIME/dimensions were checked,
            // rather than opening the file a second time after verification.
            $bytes = SiteAssets::verifyFile($path, $record);
        } catch (SiteRefused) {
            return response('Asset validation refused.', 422, ['Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
        }

        return response($bytes, 200, ['Content-Type' => $record['mime'], 'Content-Length' => (string) $record['bytes'],
            // URL capability lasts 30 minutes; stored content remains immutable.
            'Cache-Control' => 'private, max-age=900, immutable', 'ETag' => '"'.$record['sha256'].'"',
            'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'no-referrer', 'Cross-Origin-Resource-Policy' => 'same-origin']);
    }
}
