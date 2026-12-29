<?php

declare(strict_types=1);

namespace PdfValidator;

final class TrProgramDetector
{
    public const BTECH = 'btech';
    public const MTECH = 'mtech';
    public const MBA = 'mba';
    public const MCA = 'mca';

    public function detect(string $text): ?string
    {
        $normalised = strtoupper(preg_replace('/\s+/', ' ', $text) ?? '');

        if (str_contains($normalised, 'MASTER OF BUSINESS ADMINISTRATION') || preg_match('/\bMBA\b/', $normalised) === 1) {
            return self::MBA;
        }

        if (str_contains($normalised, 'MASTER IN COMPUTER APPLICATION') || preg_match('/\bM\.?C\.?A\b/', $normalised) === 1) {
            return self::MCA;
        }

        if (preg_match('/\bM\.?\s*TECH\b/', $normalised) === 1) {
            return self::MTECH;
        }

        if (preg_match('/\bB\.?\s*TECH\b/', $normalised) === 1) {
            return self::BTECH;
        }

        return null;
    }

    public function provisionalExpectedSubjects(?string $program): int
    {
        return match ($program) {
            self::MBA, self::MTECH => 7,
            self::MCA => 9,
            default => 10,
        };
    }
}
