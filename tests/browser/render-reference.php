<?php

declare(strict_types=1);

use App\Lab\Sites\ReferencePages;
use FancyCms\Document\PageDoc;
use FancyCms\Document\PageJson;
use FancyCms\Render\PageRenderer;

require dirname(__DIR__, 2).'/vendor/autoload.php';

// Pure document rendering: no application boot, database, provider or service.
$documents = ['premium' => ReferencePages::premium(), 'plain' => ReferencePages::plain()];
foreach (ReferencePages::specimens() as $name => $specimen) {
    $documents[$name] = $specimen['doc'];
}
$out = [];
foreach ($documents as $name => $doc) {
    PageDoc::assert($doc);
    $out[$name] = ['doc' => json_decode(PageJson::encodeDocument($doc), flags: JSON_THROW_ON_ERROR), 'rendered' => PageRenderer::render($doc)];
}
echo json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
