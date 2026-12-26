<?php

declare(strict_types=1);

namespace App\Lab\Lanes;

use App\Lab\Docs\DocTools;
use App\Lab\Docs\Stack;
use Composer\InstalledVersions;
use DarkSlide\Agent as DarkSlideAgent;
use DarkSlide\Schema\Schema as DeckSchema;
use HolySheet\Agent as HolySheetAgent;
use LastWord\Agent as LastWordAgent;
use LastWord\Schema\Schema as DocSchema;

/**
 * The PHP writers, in-process — what every Documents run was before lanes.
 */
final class PhpDocRuntime implements DocRuntime
{
    public function name(): string
    {
        return 'php';
    }

    public function schema(string $kind): array
    {
        // Three siblings, three different accessors: `holy-sheet` publishes
        // `Agent::toolDefinition()`, the other two `Schema::jsonSchema()`.
        return match ($kind) {
            DocTools::KIND_WORKBOOK => HolySheetAgent::toolDefinition(),
            DocTools::KIND_DECK => DeckSchema::jsonSchema(),
            DocTools::KIND_DOCUMENT => DocSchema::jsonSchema(),
        };
    }

    public function validate(string $kind, array $document): array
    {
        return match ($kind) {
            DocTools::KIND_WORKBOOK => HolySheetAgent::validate($document),
            DocTools::KIND_DECK => DarkSlideAgent::validate($document),
            DocTools::KIND_DOCUMENT => LastWordAgent::validate($document),
        };
    }

    public function write(string $kind, array $document, string $path): array
    {
        $errors = $this->validate($kind, $document);

        if ($errors !== []) {
            return $errors;
        }

        match ($kind) {
            DocTools::KIND_WORKBOOK => HolySheetAgent::write($document, $path),
            DocTools::KIND_DECK => DarkSlideAgent::write($document, $path),
            DocTools::KIND_DOCUMENT => LastWordAgent::write($document, $path),
        };

        return [];
    }

    public function read(string $kind, string $path): array
    {
        return match ($kind) {
            DocTools::KIND_WORKBOOK => HolySheetAgent::describe($path),
            DocTools::KIND_DECK => DarkSlideAgent::read($path),
            DocTools::KIND_DOCUMENT => LastWordAgent::read($path),
        };
    }

    public function package(string $kind): array
    {
        $name = DocTools::packageFor($kind);

        return ['name' => $name, 'version' => InstalledVersions::getPrettyVersion($name), 'reference' => Stack::reference($name)];
    }
}
