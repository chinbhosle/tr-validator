<?php

declare(strict_types=1);

namespace PdfValidator;

use Smalot\PdfParser\Document;
use Smalot\PdfParser\Parser;

final class PdfTextExtractor
{
    private const SUBJECT_CODE = '(?:MBA\s*[A-Z]{1,2}\s*/\s*[0-9]{4}|MBA\s*[0-9]{3}|(?:25)?MCA\s*[0-9]{3,5}|CSE[0-9]{3}|(?:ETC|EPS|MCS|MET|MEPP|AI|CE|CS|EE|ET|ME|ML)(?:[0-9]{3}[A-Z]{2,4}[0-9]{2}|[0-9]{3,5}))';
    private const ROLL_NUMBER = '(?:[A-Z]{2,5}[0-9]{5}|[A-Z]{2,5}[0-9]{2}[A-Z][0-9]{3})';

    public function extract(string $pdfPath): string
    {
        if (class_exists(Parser::class)) {
            return $this->extractWithPdfParser($pdfPath);
        }

        return $this->extractWithPdftotext($pdfPath);
    }

    public function extractProvisional(string $pdfPath): string
    {
        $text = $this->extract($pdfPath);
        $ghostscript = $this->findGhostscript();

        if ($ghostscript !== null) {
            $layoutText = $this->extractWithGhostscript($ghostscript, $pdfPath);
            $totalHints = $this->extractProvisionalTotalHints($layoutText);
            if ($totalHints !== []) {
                $text .= PHP_EOL . implode(PHP_EOL, $totalHints);
            }
        }

        return $text;
    }

    private function extractWithPdfParser(string $pdfPath): string
    {
        $parser = new Parser();
        $pdf = $parser->parseFile($pdfPath);
        $text = trim($pdf->getText());
        $positionHints = $this->extractPositionHints($pdf);

        if ($positionHints === []) {
            return $text;
        }

        return $text . PHP_EOL . implode(PHP_EOL, $positionHints);
    }

    /**
     * @return array<int, string>
     */
    private function extractPositionHints(Document $pdf): array
    {
        $hints = [];

        foreach ($pdf->getPages() as $page) {
            $items = $page->getDataTm();
            $rollItems = [];

            foreach ($items as $item) {
                $text = trim((string) ($item[1] ?? ''));
                if (preg_match('/^' . self::ROLL_NUMBER . '$/', $text) !== 1) {
                    continue;
                }

                $tm = $item[0] ?? [];
                $rollItems[] = [
                    'roll' => $text,
                    'y' => (float) ($tm[5] ?? 0),
                ];
            }

            foreach ($rollItems as $rollItem) {
                $sgpa = $this->extractSgpaNearRoll($items, $rollItem['y']);
                if ($sgpa !== null) {
                    $hints[] = '__TR_POSITIONED_SGPA__ ' . $rollItem['roll'] . ' ' . $sgpa;
                }

                foreach ($this->extractSubjectsNearRoll($items, $rollItem['y']) as $subjectLine) {
                    $hints[] = '__TR_POSITIONED_SUBJECT__ ' . $rollItem['roll'] . ' ' . $subjectLine;
                }
            }
        }

        return $hints;
    }

    /**
     * @param array<int, mixed> $items
     */
    private function extractSgpaNearRoll(array $items, float $rollY): ?string
    {
        $targetY = $rollY - 27.5;
        $tokens = [];

        foreach ($items as $position => $item) {
            $text = trim((string) ($item[1] ?? ''));
            if (preg_match('/^[0-9](?:\.[0-9]{0,2})?$/', $text) !== 1) {
                continue;
            }

            $tm = $item[0] ?? [];
            $x = (float) ($tm[4] ?? 0);
            $y = (float) ($tm[5] ?? 0);

            if ($x < 752 || $x > 775 || abs($y - $targetY) > 2.5) {
                continue;
            }

            $tokens[] = [
                'text' => $text,
                'x' => $x,
                'position' => $position,
            ];
        }

        if ($tokens === []) {
            return null;
        }

        usort($tokens, static function (array $left, array $right): int {
            $xCompare = $left['x'] <=> $right['x'];

            return $xCompare !== 0 ? $xCompare : $left['position'] <=> $right['position'];
        });

        $value = implode('', array_column($tokens, 'text'));

        return preg_match('/^[0-9]\.[0-9]{1,2}$/', $value) === 1 ? $value : null;
    }

    /**
     * @param array<int, mixed> $items
     * @return array<int, string>
     */
    private function extractSubjectsNearRoll(array $items, float $rollY): array
    {
        $subjects = [];

        for ($row = 0; $row < 5; $row++) {
            $targetY = $rollY + 0.4 - (12 * $row);

            foreach ([[240, 300, 305, 410], [430, 490, 500, 610]] as $bounds) {
                [$codeMinX, $codeMaxX, $valueMinX, $valueMaxX] = $bounds;
                $code = $this->findSubjectCodeAt($items, $targetY, $codeMinX, $codeMaxX);
                if ($code === null) {
                    continue;
                }

                $value = $this->subjectValueAt($items, $targetY, $valueMinX, $valueMaxX);
                $subjects[] = trim($code . ' ' . $value);
            }
        }

        return $subjects;
    }

    /**
     * @param array<int, mixed> $items
     */
    private function findSubjectCodeAt(array $items, float $targetY, float $minX, float $maxX): ?string
    {
        foreach ($items as $item) {
            $text = trim((string) ($item[1] ?? ''));
            if (preg_match('~^' . self::SUBJECT_CODE . '$~', $text) !== 1) {
                continue;
            }

            $tm = $item[0] ?? [];
            $x = (float) ($tm[4] ?? 0);
            $y = (float) ($tm[5] ?? 0);

            if ($x >= $minX && $x <= $maxX && abs($y - $targetY) <= 2.5) {
                return $text;
            }
        }

        return null;
    }

    /**
     * @param array<int, mixed> $items
     */
    private function subjectValueAt(array $items, float $targetY, float $minX, float $maxX): string
    {
        $tokens = [];

        foreach ($items as $position => $item) {
            $text = trim((string) ($item[1] ?? ''));
            if (
                $text === ''
                || preg_match('/^(?:[0-9]{1,3}(?:\*\*|\*)?|AA|AB|BA|BB|CA|CB|CC|FF(?:ABS)?|ABS)(?:\s+(?:[0-9]{1,3}(?:\*\*|\*)?|AA|AB|BA|BB|CA|CB|CC|FF(?:ABS)?|ABS))*$/', $text) !== 1
            ) {
                continue;
            }

            $tm = $item[0] ?? [];
            $x = (float) ($tm[4] ?? 0);
            $y = (float) ($tm[5] ?? 0);

            if ($x < $minX || $x > $maxX || abs($y - $targetY) > 2.5) {
                continue;
            }

            $tokens[] = [
                'text' => $text,
                'x' => $x,
                'position' => $position,
            ];
        }

        usort($tokens, static function (array $left, array $right): int {
            $xCompare = $left['x'] <=> $right['x'];

            return $xCompare !== 0 ? $xCompare : $left['position'] <=> $right['position'];
        });

        return implode(' ', array_column($tokens, 'text'));
    }

    private function extractWithPdftotext(string $pdfPath): string
    {
        $binary = $this->findPdftotext();

        if ($binary === null) {
            throw new ValidationException(
                'No PDF text extractor is available. Run composer install or install Poppler pdftotext.'
            );
        }

        $command = escapeshellarg($binary)
            . ' -layout '
            . escapeshellarg($pdfPath)
            . ' -';

        $output = [];
        $exitCode = 0;
        exec($command, $output, $exitCode);

        if ($exitCode !== 0) {
            throw new ValidationException('PDF text extraction failed.');
        }

        return trim(implode(PHP_EOL, $output));
    }

    private function findPdftotext(): ?string
    {
        $command = strtoupper(substr(PHP_OS, 0, 3)) === 'WIN' ? 'where pdftotext' : 'command -v pdftotext';
        $output = [];
        $exitCode = 0;
        exec($command, $output, $exitCode);

        if ($exitCode !== 0 || $output === []) {
            return null;
        }

        return trim($output[0]);
    }

    private function extractWithGhostscript(string $binary, string $pdfPath): string
    {
        $outputFile = tempnam(sys_get_temp_dir(), 'tr-gs-');
        if ($outputFile === false) {
            return '';
        }

        $command = escapeshellarg($binary)
            . ' -dSAFER -dBATCH -dNOPAUSE -q -sDEVICE=txtwrite'
            . ' -sOutputFile=' . escapeshellarg($outputFile)
            . ' ' . escapeshellarg($pdfPath);

        $output = [];
        $exitCode = 0;
        exec($command, $output, $exitCode);
        $text = $exitCode === 0 && is_file($outputFile)
            ? trim((string) file_get_contents($outputFile))
            : '';
        @unlink($outputFile);

        return $text;
    }

    private function findGhostscript(): ?string
    {
        $candidates = [];

        if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
            $candidates[] = 'C:\\Program Files\\PDF24\\gs\\bin\\gswin64c.exe';
            $candidates[] = 'C:\\Program Files\\gs\\gs10.07.0\\bin\\gswin64c.exe';
            $command = 'where gswin64c 2>NUL';
        } else {
            $command = 'command -v gs';
        }

        $output = [];
        $exitCode = 0;
        exec($command, $output, $exitCode);
        if ($exitCode === 0 && $output !== []) {
            array_unshift($candidates, trim($output[0]));
        }

        foreach ($candidates as $candidate) {
            if ($candidate !== '' && is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    private function extractProvisionalTotalHints(string $text): array
    {
        $hints = [];
        preg_match_all('/\b([A-Z]{3}[0-9]{5})\b/', $text, $rollMatches, PREG_OFFSET_CAPTURE);
        $rolls = $rollMatches[1] ?? [];

        foreach ($rolls as $position => $rollMatch) {
            $roll = $rollMatch[0];
            $start = $rollMatch[1] + strlen($roll);
            $end = isset($rolls[$position + 1]) ? $rolls[$position + 1][1] : strlen($text);
            $studentText = substr($text, $start, min($end - $start, 1800));

            if (preg_match('/\b([0-9]{3})\s+(Pass|Fail)\b/', $studentText, $totalMatch) === 1) {
                $hints[] = '__PROVISIONAL_TOTAL__ ' . $roll . ' ' . $totalMatch[1];
            }
        }

        return $hints;
    }
}
