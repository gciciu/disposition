<?php

namespace App\Service;

/**
 * Builds route display codes like "KW 26/45 S. Mustermann I" from a source filename
 * + scheduled date + driver short name + per-courier per-week import sequence
 * (Roman numeral; first import in the week → I, second → II; resets each week).
 *
 * Letter code comes from the filename (e.g. "… KW 40.pdf" → KW); year/week come from the date.
 */
class RouteCodeNameBuilder
{
    public function build(
        string $filename,
        \DateTimeImmutable $scheduledDate,
        ?string $fallbackName = null,
        ?int $importSequence = null,
        ?string $driverFullName = null,
    ): string {
        $letterCode = $this->extractLetterCode($filename, $fallbackName);

        // ISO-8601 week-numbering year + week (o / W), matching PDF "KW 26/40" = yy/ww.
        $shortYear = ((int) $scheduledDate->format('o')) % 100;
        $week = (int) $scheduledDate->format('W');

        $base = sprintf('%s %02d/%02d', $letterCode, $shortYear, $week);

        $driverShort = null !== $driverFullName ? $this->formatDriverShortName($driverFullName) : null;
        if (null !== $driverShort) {
            $base .= ' '.$driverShort;
        }

        if (null !== $importSequence && $importSequence > 0) {
            return $base.' '.$this->toRoman($importSequence);
        }

        return $base;
    }

    /**
     * "Sergey Voznyuk" → "S. Voznyuk"; single-token names stay as-is.
     */
    public function formatDriverShortName(?string $fullName): ?string
    {
        if (null === $fullName) {
            return null;
        }

        $parts = preg_split('/\s+/u', trim($fullName), -1, PREG_SPLIT_NO_EMPTY);
        if (false === $parts || [] === $parts) {
            return null;
        }

        if (1 === \count($parts)) {
            return $parts[0];
        }

        $initial = mb_strtoupper(mb_substr($parts[0], 0, 1));
        $surname = $parts[\count($parts) - 1];

        return $initial.'. '.$surname;
    }

    public function extractLetterCode(string $filename, ?string $fallbackName = null): string
    {
        $base = pathinfo($filename, PATHINFO_FILENAME);
        $fromFile = $this->matchLetterCode($base);
        if (null !== $fromFile) {
            return $fromFile;
        }

        if (null !== $fallbackName && '' !== trim($fallbackName)) {
            $fromFallback = $this->matchLetterCode($fallbackName);
            if (null !== $fromFallback) {
                return $fromFallback;
            }
        }

        return 'KW';
    }

    /**
     * Reads a trailing Roman numeral from a route name ("KW 26/45 S. Mustermann II" → 2).
     */
    public function extractSequence(?string $name): ?int
    {
        if (null === $name) {
            return null;
        }

        $name = trim($name);
        if ('' === $name) {
            return null;
        }

        if (!preg_match('/\s([IVXLCDM]+)\s*$/u', $name, $m)) {
            return null;
        }

        return $this->fromRoman($m[1]);
    }

    public function toRoman(int $number): string
    {
        if ($number < 1) {
            throw new \InvalidArgumentException('Roman numeral sequence must be >= 1');
        }

        $map = [
            1000 => 'M',
            900 => 'CM',
            500 => 'D',
            400 => 'CD',
            100 => 'C',
            90 => 'XC',
            50 => 'L',
            40 => 'XL',
            10 => 'X',
            9 => 'IX',
            5 => 'V',
            4 => 'IV',
            1 => 'I',
        ];

        $result = '';
        foreach ($map as $value => $numeral) {
            while ($number >= $value) {
                $result .= $numeral;
                $number -= $value;
            }
        }

        return $result;
    }

    public function fromRoman(string $roman): ?int
    {
        $roman = strtoupper(trim($roman));
        if ('' === $roman || !preg_match('/^[IVXLCDM]+$/', $roman)) {
            return null;
        }

        $map = [
            'M' => 1000,
            'D' => 500,
            'C' => 100,
            'L' => 50,
            'X' => 10,
            'V' => 5,
            'I' => 1,
        ];

        $total = 0;
        $length = strlen($roman);
        for ($i = 0; $i < $length; ++$i) {
            $current = $map[$roman[$i]];
            $next = $i + 1 < $length ? $map[$roman[$i + 1]] : 0;
            if ($current < $next) {
                $total -= $current;
            } else {
                $total += $current;
            }
        }

        return $total > 0 ? $total : null;
    }

    private function matchLetterCode(string $value): ?string
    {
        $value = trim($value);
        if ('' === $value) {
            return null;
        }

        // "… KW 40 …", "KW 26/40 …", "KW40" — letters next to a week(/year) number
        if (preg_match('/\b([A-Za-zÄÖÜäöü]{1,10})\s*\d{1,2}(?:\s*\/\s*\d{2})?\b/u', $value, $m)) {
            return mb_strtoupper($m[1]);
        }

        return null;
    }
}
