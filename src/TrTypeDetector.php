<?php

declare(strict_types=1);

namespace PdfValidator;

final class TrTypeDetector
{
    public const FINAL = 'final';
    public const PROVISIONAL = 'provisional';
    public const BACKLOG = 'backlog';
    public const REVALUATION = 'revaluation';

    public function detect(string $text): ?string
    {
        $normalised = strtoupper(preg_replace('/\s+/', ' ', $text) ?? '');

        if (str_contains($normalised, 'BACKLOG TABULATION REGISTER')) {
            return self::BACKLOG;
        }

        if (str_contains($normalised, 'REVALUATION TABULATION REGISTER')) {
            return self::REVALUATION;
        }

        if (str_contains($normalised, 'PROVISIONAL TABULATION REGISTER')) {
            return self::PROVISIONAL;
        }

        if (str_contains($normalised, 'FINAL TABULATION REGISTER') || str_contains($normalised, 'TABULATION REGISTER')) {
            return self::FINAL;
        }

        return null;
    }

    public function assertType(string $text, string $expected): void
    {
        $detected = $this->detect($text);

        if ($detected === null || $detected === $expected) {
            return;
        }

        throw new ValidationException(
            'This PDF appears to be a ' . $this->label($detected) . '. Please use the ' . $this->label($expected) . ' page.'
        );
    }

    private function label(string $type): string
    {
        return match ($type) {
            self::BACKLOG => 'Backlog Tabulation Register',
            self::REVALUATION => 'Revaluation Tabulation Register',
            self::PROVISIONAL => 'Provisional Tabulation Register',
            self::FINAL => 'Final Tabulation Register',
            default => 'TR',
        };
    }
}
