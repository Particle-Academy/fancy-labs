{{--
    A saved site as a visitor gets it (App\Http\Controllers\SiteConfigController::view):
    PageRenderer's stylesheet in the head and its HTML in the body, then
    fancy-cms-ui mounts over it from the same configuration (resources/js/site-viewer.tsx).
    The host baseline is the one the lab's capture uses (SiteRenderController).
--}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }}</title>
    @if ($description)
        <meta name="description" content="{{ $description }}">
    @endif
    <style nonce="{{ $nonce }}">html,body{margin:0;padding:0}body{font-family:var(--cms-font-body,system-ui,sans-serif);color:var(--cms-color-ink,#0f172a);background:var(--cms-color-surface,#fff)}</style>
    @foreach ($parts as $part)
        {!! $part['style'] !!}
    @endforeach
    @viteReactRefresh
    @vite('resources/js/site-viewer.tsx')
</head>
<body>
    <div id="saved-site" data-saved-site-route="{{ $payload['route'] }}">@if ($regions){!! $parts['header']['html'] ?? '' !!}<main>{!! $parts['page']['html'] !!}</main>{!! $parts['footer']['html'] ?? '' !!}@else{!! $parts['page']['html'] !!}@endif</div>
    <script type="application/json" id="saved-site-data" nonce="{{ $nonce }}">{!! json_encode($payload, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) !!}</script>
</body>
</html>
