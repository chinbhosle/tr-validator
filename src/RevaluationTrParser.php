<?php

declare(strict_types=1);

namespace PdfValidator;

final class RevaluationTrParser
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
                'mother_name' => $tail['mother_name'],
                'enrollment_number' => $tail['enrollment_number'],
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
            preg_match('/^([0-9]{8,})(.*)$/', $lines[$index], $motherMatch) !== 1
            || !is_numeric($lines[$index + 1])
            || preg_match('/^(.+?)(' . self::ROLL_NUMBER . ')$/', $lines[$index + 2], $applicantMatch) !== 1
            || !in_array($lines[$index + 3], ['Pass', 'Fail'], true)
            || !in_array($lines[$index + 4], ['Male', 'Female'], true)
        ) {
            return null;
        }

        return [
            'enrollment_number' => $motherMatch[1],
            'mother_name' => trim($motherMatch[2]),
            'mark_obtained' => (int) $lines[$index + 1],
            'applicant_name' => trim($applicantMatch[1]),
            'roll_number' => $applicantMatch[2],
            'result' => $lines[$index + 3],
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
            preg_match_all('/([0-9]{1,3})(\*\*|\*)?#?/', $segment, $markMatches, PREG_SET_ORDER);

            $markTokens = array_slice($markMatches, 0, 2);
            $marks = array_map(static fn (array $mark): int => (int) $mark[1], $markTokens);
            $markers = array_map(static fn (array $mark): string => $mark[2] ?? '', $markTokens);

            $subjects[] = [
                'code' => $code,
                'revaluation' => str_contains($segment, '#'),
                'component_1' => $marks[0] ?? null,
                'component_1_marker' => $markers[0] ?? '',
                'component_2' => $marks[1] ?? null,
                'component_2_marker' => $markers[1] ?? '',
                'absent' => preg_match('/(?:^|[^A-Z])ABS(?:[^A-Z]|$)/i', $segment) === 1,
                'grade' => stripos($segment, 'FF') !== false ? 'FF' : null,
                'total' => array_sum($marks),
                'raw' => trim($code . ' ' . $segment),
            ];
        }

        return $subjects;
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
