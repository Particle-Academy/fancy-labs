<?php

declare(strict_types=1);

namespace App\Lab\Certify;

/** Document writers migrated to retained Python environments, rather than shared pip swaps. */
final class DocumentPythonPackages
{
    /** @return array<string,mixed>|null */
    public static function find(string $repo): ?array
    {
        return $repo === 'holy-sheet-py' ? CertifiedPackages::find($repo) : null;
    }

    public static function repoForKind(string $kind): ?string
    {
        return $kind === self::find('holy-sheet-py')['kind'] ? 'holy-sheet-py' : null;
    }

    /** A separate sibling of the configured shared venv; never a directory inside it. */
    public static function candidateRoot(): string
    {
        return rtrim((string) config('lab.lanes.python_venv'), '/\\').'-candidates';
    }
}
