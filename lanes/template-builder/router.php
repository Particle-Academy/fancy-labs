<?php

declare(strict_types=1);

/*
| The `template-builder-v1` host: `php -S 127.0.0.1:<port> router.php`, run in
| the template benchmark's Composer host (App\Lab\Template\TemplateHost: the
| fancy-template candidate on a path repository, the released fine-print from
| Packagist), so it renders exactly as a consumer's server does.
|
|   POST /preview        {template, data} -> Template::render, Agent::toBytes;
|                        answers {key, count, aspect}. The bytes are kept under
|                        TB_RUN_DIR/previews/<key>.pdf.
|   GET  /pages/<key>/<n>.png?scale=s
|                        page n of a kept preview, drawn by fine-print's own
|                        renderer: the builder's EXACT preview.
|   POST /verify         {template, data} -> the same render done directly, with
|                        no builder involved: inspect issues, page count and each
|                        page's sha256 at scale 1. The checks compare it with what
|                        the builder previewed.
|   GET  /lab/health     200.
|
| A TemplateError answers 422 with its code and pointer, never a data value.
*/

require getcwd().'/vendor/autoload.php';

use Composer\InstalledVersions;
use FancyTemplate\Template;
use FancyTemplate\TemplateError;
use FinePrint\Agent;
use FinePrint\Render\Renderer;

$runDir = rtrim((string) getenv('TB_RUN_DIR'), '/\\');
$uri = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

$json = static function (int $status, array $body): bool {
    http_response_code($status);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_UNESCAPED_SLASHES);

    return true;
};

$input = static function (): array {
    $body = json_decode((string) file_get_contents('php://input'), true);

    return is_array($body) ? $body : [];
};

/** Render and write, or answer the refusal. @return array{bytes:string}|array{error:array<string,mixed>} */
$render = static function (mixed $template, mixed $data): array {
    try {
        $doc = Template::render($template, is_array($data) ? $data : []);
    } catch (TemplateError $e) {
        return ['error' => ['code' => $e->errorCode, 'path' => $e->path]];
    }
    $errors = Agent::validate($doc);
    if ($errors !== []) {
        return ['error' => ['code' => 'FINE_PRINT_INVALID', 'path' => (string) ($errors[0]['path'] ?? ''), 'message' => (string) ($errors[0]['message'] ?? '')]];
    }

    return ['bytes' => Agent::toBytes($doc), 'doc' => $doc];
};

if ($method === 'GET' && $uri === '/lab/health') {
    return $json(200, ['ok' => true]);
}

if ($method === 'POST' && $uri === '/preview') {
    $in = $input();
    $out = $render($in['template'] ?? null, $in['data'] ?? []);
    if (isset($out['error'])) {
        return $json(422, $out['error']);
    }
    $key = hash('sha256', $out['bytes']);
    @mkdir($runDir.'/previews', 0777, true);
    file_put_contents($runDir.'/previews/'.$key.'.pdf', $out['bytes']);
    $first = Renderer::render($out['bytes'], 1, 0.25);

    return $json(200, ['key' => $key, 'count' => Agent::pageCount($out['bytes']), 'aspect' => $first->width / max(1, $first->height)]);
}

if ($method === 'GET' && preg_match('#^/pages/([0-9a-f]{64})/([1-9][0-9]{0,3})\.png$#', $uri, $m) === 1) {
    $file = $runDir.'/previews/'.$m[1].'.pdf';
    if (! is_file($file)) {
        return $json(404, ['code' => 'NO_PREVIEW']);
    }
    $bytes = (string) file_get_contents($file);
    $page = (int) $m[2];
    if ($page > Agent::pageCount($bytes)) {
        return $json(404, ['code' => 'NO_PAGE']);
    }
    $scale = max(0.25, min(3.0, (float) ($_GET['scale'] ?? 1)));
    http_response_code(200);
    header('Content-Type: image/png');
    header('Cache-Control: no-store');
    echo Renderer::render($bytes, $page, $scale)->png();

    return true;
}

if ($method === 'POST' && $uri === '/verify') {
    $in = $input();
    $inspect = Template::inspect($in['template'] ?? null);
    $out = $render($in['template'] ?? null, $in['data'] ?? []);
    if (isset($out['error'])) {
        return $json(200, ['inspect' => $inspect, 'error' => $out['error']]);
    }
    $count = Agent::pageCount($out['bytes']);
    $pages = [];
    for ($p = 1; $p <= $count; $p++) {
        $pages[] = hash('sha256', Renderer::render($out['bytes'], $p, 1.0)->png());
    }

    return $json(200, ['inspect' => $inspect, 'count' => $count, 'pages' => $pages, 'document' => $out['doc'],
        'versions' => ['fancy-template' => InstalledVersions::getPrettyVersion('particle-academy/fancy-template'),
            'fine-print' => InstalledVersions::getPrettyVersion('particle-academy/fine-print')]]);
}

return $json(404, ['code' => 'NOT_FOUND']);
