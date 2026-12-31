<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use FinePrint\Agent;
use FinePrint\Tests\Support\Encryptor;
use FinePrint\Tests\Support\PdfBuilder;

$job = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
$helpers = [
    'PdfBuilder.php' => '67778db8fad85237ac9945f4ad3ffb213e3422c48667bb4549046671d95fcc25',
    'Encryptor.php' => '87b2701533ba0d9bbdfd2f583dfa1811e1b30eaa94a50d5c58d8501bac009ad2',
];
// Immutable upstream test inputs are data fixtures, not formatter targets.
foreach ($helpers as $name => $hash) {
    $file = __DIR__.'/fixtures/'.$name.'.fixture';
    if (! is_file($file) || ! hash_equals($hash, hash_file('sha256', $file))) {
        throw new RuntimeException('The pinned PHP PDF fixture helper changed: '.$name);
    }
}
require $job['autoload'];
foreach (array_keys($helpers) as $name) {
    require __DIR__.'/fixtures/'.$name.'.fixture';
}
$root = $job['directory'];
if (file_exists($root.'/pdf-reader-oracle.json') || file_exists($root.'/inputs')) {
    throw new RuntimeException('Existing PDF fixture evidence is preserved.');
}
mkdir($root.'/inputs');
$plain = Agent::toBytes(['blocks' => [
    ['type' => 'paragraph', 'runs' => [['text' => 'Page one total 27']]],
    ['type' => 'pageBreak'],
    ['type' => 'paragraph', 'runs' => [['text' => 'Page two total 42']]],
]]);
// The guarded public writer intentionally refuses hidden text. Its original
// test producer supplies the exact hostile PDF operators without disabling it.
$hidden = PdfBuilder::textPdf([PdfBuilder::line('Visible text')."BT 3 Tr /F1 12 Tf 72 650 Td (private fixture note) Tj ET\n"])->build();
$inputs = ['plain' => $plain, 'hidden' => $hidden,
    'encrypted' => Encryptor::pdf(['Encrypted fixture'], ['revision' => 3, 'userPassword' => 'example-password']),
    'damaged' => substr($plain, 0, 8)."\nnot an object in sight\n%%EOF\n"];
$cases = [];
foreach ($inputs as $name => $bytes) {
    file_put_contents($root.'/inputs/'.$name.'.pdf', $bytes);
    $cases[$name] = ['sha256' => hash('sha256', $bytes), 'bytes' => strlen($bytes), 'read' => Agent::read($bytes, ['words' => true, 'source' => 'bytes'])];
}
$original = Agent::readUnredacted($hidden, ['words' => true, 'source' => 'bytes']);
$oracle = ['schema' => 'flabs.pdf-reader-oracle.v1', 'cases' => $cases, 'hidden_original' => $original['pages'][0]['text'] ?? null,
    'php_package' => ['version' => InstalledVersions::getPrettyVersion('particle-academy/fine-print'),
        'reference' => InstalledVersions::getReference('particle-academy/fine-print')],
    'fixture_helpers' => ['source' => 'Particle-Academy/fine-print', 'commit' => '4e85de62293afabe1cab389748f2ae0d456cb643',
        'sha256' => $helpers]];
file_put_contents($root.'/pdf-reader-oracle.json', json_encode($oracle, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
