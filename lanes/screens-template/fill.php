<?php

declare(strict_types=1);
use FancyExpr\Expr;
use FancyTemplate\Template;
use FancyTemplate\TemplateError;

$job = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
require $job['fixture']['dir'].'/php/vendor/autoload.php';
$input = json_decode(file_get_contents($job['saved']), false, flags: JSON_THROW_ON_ERROR);
$options = json_decode(json_encode($input->options), true, flags: JSON_THROW_ON_ERROR);
$document = Template::render($input->template, $input->data, $options);
$input->template->document->children[0]->props = (object) ['href' => '{{ title }}'];
$refused = null;
$rendered = false;
try {
    Template::render($input->template, $input->data, $options);
    $rendered = true;
} catch (TemplateError $error) {
    $refused = ['code' => $error->errorCode, 'path' => $error->path];
}
$loaded = (new ReflectionClass(Template::class))->getFileName();
// Diagnostic class loading only; this is never treated as executed-package usage.
$expression = class_exists(Expr::class, false) ? (new ReflectionClass(Expr::class))->getFileName() : null;
file_put_contents($argv[2], json_encode(['document' => $document, 'refused' => $refused, 'rendered_unsafe' => $rendered,
    'expression' => $expression === null ? null : ['file' => $expression, 'sha256' => hash_file('sha256', $expression)],
    'loaded' => ['file' => $loaded, 'sha256' => hash_file('sha256', $loaded)]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
