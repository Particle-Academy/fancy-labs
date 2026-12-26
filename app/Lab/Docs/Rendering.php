<?php

declare(strict_types=1);

namespace App\Lab\Docs;

/**
 * What a render produced: a PDF a person (or a vision model) can look at, its
 * page count, and -- for a workbook -- every sheet's computed cell values.
 *
 * A failed render carries its reason and nothing else. It is never a verdict
 * about the document's quality: "could not render" and "rendered plain" are
 * different facts, and conflating them is how a lab reports defects it never saw.
 */
final readonly class Rendering
{
    /** @param array<string, list<list<string>>> $sheets */
    private function __construct(
        public bool $ok,
        public ?string $pdfPath,
        public int $pages,
        public array $sheets,
        public ?string $failure,
    ) {}

    /** @param array<string, list<list<string>>> $sheets */
    public static function rendered(string $pdfPath, int $pages, array $sheets = []): self
    {
        return new self(true, $pdfPath, $pages, $sheets, null);
    }

    public static function failed(string $reason): self
    {
        return new self(false, null, 0, [], $reason);
    }

    /** A computed value by sheet and A1 reference, or null if there is none. */
    public function value(string $sheet, string $cell): ?string
    {
        if (! preg_match('/^([A-Z]+)([0-9]+)$/', strtoupper($cell), $m)) {
            return null;
        }
        $col = 0;
        foreach (str_split($m[1]) as $ch) {
            $col = $col * 26 + (ord($ch) - 64);
        }

        return $this->sheets[$sheet][(int) $m[2] - 1][$col - 1] ?? null;
    }

    /** A computed value as a number, read through its display format; null if not numeric. */
    public function number(string $sheet, string $cell): ?float
    {
        $value = $this->value($sheet, $cell);

        return $value === null ? null : self::numeric($value);
    }

    /**
     * "18.4%" -> 0.184, "1,250,000.50" -> 1250000.5, "Growth" -> null.
     *
     * LibreOffice exports percentages AS SHOWN even when asked for raw values
     * (currency comes out raw), so a percentage is only as precise as its format
     * displays it. A check comparing one must allow for that, not read it as a
     * calculation error.
     */
    public static function numeric(string $value): ?float
    {
        $v = trim($value);
        $percent = str_ends_with($v, '%');
        $v = str_replace(',', '', $percent ? substr($v, 0, -1) : $v);
        if ($v === '' || ! is_numeric($v)) {
            return null;
        }

        $n = (float) $v;

        return $percent ? round($n / 100, 12) : $n;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'ok' => $this->ok,
            'pdf' => $this->pdfPath === null ? null : basename($this->pdfPath),
            'pages' => $this->pages,
            'sheets' => array_keys($this->sheets),
            'failure' => $this->failure,
        ];
    }
}
