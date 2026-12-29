<?php

declare(strict_types=1);

namespace PdfValidator;

final class ProvisionalTrParser
{
    private const SIMPLE_SUBJECT_CODE = '(?:CSE[0-9]{3}|(?:ETC|EPS|MCS|MET|MEPP|AI|CE|CS|EE|ET|ME|ML)(?:[0-9]{3}[A-Z]{2,4}[0-9]{2}|[0-9]{3,5}))';
    private const BUSINESS_SUBJECT_CODE = 'MBA\s*[A-Z]{1,2}\s*/\s*[0-9]{4}|MBA\s*[0-9]{3}|(?:25)?MCA\s*[0-9]{3,5}';
    private const SUBJECT_CODE = '(?:' . self::BUSINESS_SUBJECT_CODE . '|' . self::SIMPLE_SUBJECT_CODE . ')';
    private const ROLL_NUMBER = '[A-Z]{2,5}[0-9]{2}[A-Z]?[0-9]+';

    /**
     * @return array{students: array<int, array<string, mixed>>, subject_codes: array<int, string>, skipped_lines: array<int, string>}
     */
    public function parse(string $text): array
    {
        $lines = $this->normaliseLines($text);
        $totalHints = $this->parseTotalHints($lines);
        $students = [];
        $subjectCodes = [];
        $skippedLines = [];
        $index = 0;

        while ($index < count($lines)) {
            if (stripos($lines[$index], 'Subwise Statistics') !== false) {
                break;
            }

            if (!$this->isSubjectLine($lines[$index])) {
                $index++;
                continue;
            }

            $subjectLines = [];
            while ($index < count($lines) && $this->isSubjectLine($lines[$index])) {
                $subjectLines[] = $lines[$index];
                $index++;
            }

            $tail = $this->parseStudentTail($lines, $index);
            if ($tail === null) {
                $skippedLines[] = implode(' | ', $subjectLines);
                continue;
            }

            $subjects = $this->parseSubjects($subjectLines);
            foreach ($subjects as $subject) {
                $subjectCodes[$subject['code']] = true;
            }

            $students[] = [
                'roll_number' => $tail['roll_number'],
                'applicant_name' => $tail['applicant_name'],
                'mother_name' => $this->parseMotherName($tail['mother_enrollment']),
                'enrollment_number' => $this->parseEnrollmentNumber($tail['mother_enrollment']),
                'gender' => $tail['gender'],
                'subjects' => $subjects,
                'mark_obtained' => $totalHints[$tail['roll_number']] ?? $tail['mark_obtained'],
                'result' => $tail['result'],
            ];

            $index += $tail['line_count'];
        }

        $subjectCodes = array_keys($subjectCodes);
        sort($subjectCodes);

        return [
            'students' => $students,
            'subject_codes' => $subjectCodes,
            'skipped_lines' => $skippedLines,
        ];
    }

    /**
     * @param array<int, string> $lines
     * @return array<string, int>
     */
    private function parseTotalHints(array $lines): array
    {
        $totals = [];

        foreach ($lines as $line) {
            if (preg_match('/^__PROVISIONAL_TOTAL__\s+(' . self::ROLL_NUMBER . ')\s+([0-9]{3})$/', $line, $match) === 1) {
                $totals[$match[1]] = (int) $match[2];
            }
        }

        return $totals;
    }

    /**
     * @return array<int, string>
     */
    private function normaliseLines(string $text): array
    {
        $rawLines = preg_split('/\R/', $text) ?: [];
        $lines = [];

        foreach ($rawLines as $line) {
            $line = trim(preg_replace('/\s+/', ' ', $line) ?? '');
            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    private function isSubjectLine(string $line): bool
    {
        return preg_match('~^' . self::SUBJECT_CODE . '\s+~', $line) === 1;
    }

    /**
     * @param array<int, string> $lines
     * @return array<string, mixed>|null
     */
    private function parseStudentTail(array $lines, int $index): ?array
    {
        if (!isset($lines[$index + 4])) {
            return null;
        }

        if (
            preg_match('/^' . self::ROLL_NUMBER . '$/', $lines[$index + 2]) !== 1
            || preg_match('/^([0-9]+)\s+(Pass|Fail)$/', $lines[$index + 3], $resultMatch) !== 1
            || !in_array($lines[$index + 4], ['Male', 'Female'], true)
        ) {
            return null;
        }

        return [
            'applicant_name' => $lines[$index],
            'mother_enrollment' => $lines[$index + 1],
            'roll_number' => $lines[$index + 2],
            'mark_obtained' => (int) $resultMatch[1],
            'result' => $resultMatch[2],
            'gender' => $lines[$index + 4],
            'line_count' => 5,
        ];
    }

    /**
     * @param array<int, string> $subjectLines
     * @return array<int, array<string, mixed>>
     */
    private function parseSubjects(array $subjectLines): array
    {
        $subjects = [];
        $joined = implode(' ', $subjectLines);
        preg_match_all('~' . self::SUBJECT_CODE . '~', $joined, $codeMatches, PREG_OFFSET_CAPTURE);
        $codes = $codeMatches[0] ?? [];

        foreach ($codes as $position => $codeMatch) {
            $rawCode = $codeMatch[0];
            $code = $this->normaliseSubjectCode($rawCode);
            $segmentStart = $codeMatch[1] + strlen($rawCode);
            $segmentEnd = isset($codes[$position + 1]) ? $codes[$position + 1][1] : strlen($joined);
            $segment = trim(substr($joined, $segmentStart, $segmentEnd - $segmentStart));
            preg_match_all('/([0-9]{1,3})(\*\*|\*)?/', $segment, $markMatches, PREG_SET_ORDER);

            $markTokens = array_slice($markMatches, 0, 2);
            $marks = array_map(static fn (array $mark): int => (int) $mark[1], $markTokens);
            $markers = array_map(static fn (array $mark): string => $mark[2] ?? '', $markTokens);

            $subjects[] = [
                'code' => $code,
                'component_1' => $marks[0] ?? null,
                'component_1_marker' => $markers[0] ?? '',
                'component_2' => $marks[1] ?? null,
                'component_2_marker' => $markers[1] ?? '',
                'absent' => stripos($segment, 'ABS') !== false,
                'grade' => stripos($segment, 'FF') !== false ? 'FF' : null,
                'total' => array_sum($marks),
                'raw' => trim($code . ' ' . $segment),
            ];
        }

        return $subjects;
    }

    private function parseMotherName(string $value): string
    {
        return trim(preg_replace('/\s+[0-9]{8,}$/', '', $value) ?? $value);
    }

    private function parseEnrollmentNumber(string $value): ?string
    {
        if (preg_match('/([0-9]{8,})$/', $value, $match) !== 1) {
            return null;
        }

        return $match[1];
    }

    private function normaliseSubjectCode(string $code): string
    {
        $code = trim(preg_replace('/\s+/', ' ', $code) ?? $code);
        $code = preg_replace('/\s*\/\s*/', '/', $code) ?? $code;
        $code = preg_replace('/^(MBA|MCA)\s+([0-9]{3})$/', '$1$2', $code) ?? $code;
        $code = preg_replace('/^MBA\s*([A-Z]{1,2}\/[0-9]{4})$/', 'MBA $1', $code) ?? $code;

        return $code;
    }
}
