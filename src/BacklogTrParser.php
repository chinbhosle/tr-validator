<?php

declare(strict_types=1);

namespace PdfValidator;

final class BacklogTrParser
{
    private const SUBJECT_PREFIX = 'CSE|ETC|EPS|MCS|MET|MEPP|MBA|MCA|AI|CE|CS|EE|ET|ME|ML';
    private const SIMPLE_SUBJECT_CODE = '(?:CSE[0-9]{3}|(?:ETC|EPS|MCS|MET|MEPP|AI|CE|CS|EE|ET|ME|ML)(?:[0-9]{3}[A-Z]{2,4}[0-9]{2}|[0-9]{3,5}))';
    private const BUSINESS_SUBJECT_CODE = 'MBA\s*[A-Z]{1,2}\s*/\s*[0-9]{4}|MBA\s*[0-9]{3}|(?:25)?MCA\s*[0-9]{3,5}';
    private const SUBJECT_CODE = '(?:' . self::BUSINESS_SUBJECT_CODE . '|' . self::SIMPLE_SUBJECT_CODE . ')';
    private const SUBJECT_TOKEN = '(?:(?<![A-Z])|(?<=AA)|(?<=AB)|(?<=BA)|(?<=BB)|(?<=CA)|(?<=CB)|(?<=CC)|(?<=FF))(?:ABS)?#?' . self::SUBJECT_CODE;
    private const ROLL_NUMBER = '(?:[A-Z]{2,5}[0-9]{5}|[A-Z]{2,5}[0-9]{2}[A-Z][0-9]{3})';
    private const GRADE = 'AA|AB|BA|BB|CA|CB|CC|FF';

    /**
     * @return array{students: array<int, array<string, mixed>>, subject_credits: array<string, float>, subject_names: array<string, string>, skipped_lines: array<int, string>}
     */
    public function parse(string $text): array
    {
        $lines = $this->normaliseLines($text);
        $students = [];
        $subjectCredits = $this->parseSubjectCredits($text);
        $subjectNames = $this->parseSubjectNames($text);
        $skippedLines = [];
        $currentTotalCredits = null;
        $index = 0;

        while ($index < count($lines)) {
            if ($this->isTotalCreditsLine($lines, $index)) {
                $currentTotalCredits = $this->parseTotalCredits($lines, $index);
                $index++;
                continue;
            }

            if (stripos($lines[$index], 'Subwise Statistics') !== false) {
                break;
            }

            if (!$this->isSubjectLine($lines[$index])) {
                $index++;
                continue;
            }

            $subjectLines = [];
            while (
                $index < count($lines)
                && $this->isSubjectLine($lines[$index])
                && !$this->isStudentTailStart($lines, $index)
            ) {
                $subjectLines[] = $lines[$index];
                $index++;
            }

            $tail = $this->parseStudentTail($lines, $index, $currentTotalCredits);
            if ($tail === null) {
                $skippedLines[] = implode(' | ', $subjectLines);
                continue;
            }

            $subjects = $this->parseSubjects($subjectLines);
            $students[] = [
                'roll_number' => $tail['roll_number'],
                'applicant_name' => $tail['applicant_name'],
                'mother_name' => $tail['mother_name'],
                'enrollment_number' => $tail['enrollment_number'],
                'gender' => $tail['gender'],
                'subjects' => $subjects,
                'subject_credits' => $subjectCredits,
                'mark_obtained' => $tail['mark_obtained'],
                'result' => $tail['result'],
                'sgpa' => $tail['sgpa'],
                'cgpa' => $tail['cgpa'],
                'total_credits' => $currentTotalCredits,
                'earned_credits' => $tail['earned_credits'],
                'egp' => $tail['egp'],
            ];

            $index += $tail['line_count'];
        }

        return [
            'students' => $students,
            'subject_credits' => $subjectCredits,
            'subject_names' => $subjectNames,
            'skipped_lines' => $skippedLines,
        ];
    }

    /**
     * @return array<string, float>
     */
    private function parseSubjectCredits(string $text): array
    {
        $normalised = trim(preg_replace('/\s+/', ' ', $text) ?? '');
        $normalised = preg_replace('/\b([A-Z]{2,4}[0-9]{3}[A-Z]{2,4}[0-9])\s+([0-9])\b/', '$1$2', $normalised) ?? $normalised;
        $credits = [];
        preg_match_all(
            '~\b(' . self::SUBJECT_CODE . ')\s+[0-9]+\s+[0-9]+\s+[0-9]+\s+[0-9]+(?:\.[0-9]+)?\s*(.+?)\s*([0-9]+(?:\.[0-9]+)?)(?=\s+' . self::SUBJECT_CODE . '\s+[0-9]+\s+[0-9]+\s+[0-9]+\s+[0-9]+(?:\.[0-9]+)?|\s+GirlsBoysExmTotal|\s+Pass %|\s+Appeared|\s+Code Sub Name|$)~',
            $normalised,
            $matches,
            PREG_SET_ORDER
        );

        foreach ($matches as $match) {
            $credits[$this->normaliseSubjectCode($match[1])] = (float) $match[3];
        }

        ksort($credits);

        return $credits;
    }

    /**
     * @return array<string, string>
     */
    private function parseSubjectNames(string $text): array
    {
        $normalised = trim(preg_replace('/\s+/', ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
        $normalised = preg_replace('/\b(' . self::SUBJECT_PREFIX . ')\s+([0-9]{3})\b/', '$1$2', $normalised) ?? $normalised;
        $names = [];

        preg_match_all(
            '~\b(' . self::SUBJECT_CODE . ')\s+[0-9]+\s+[0-9]+\s+[0-9]+\s+[0-9]+(?:\.[0-9]+)?\s*(.+?)\s*([0-9]+(?:\.[0-9]+)?)(?=\s+' . self::SUBJECT_CODE . '\s+[0-9]+\s+[0-9]+\s+[0-9]+\s+[0-9]+(?:\.[0-9]+)?|\s+GirlsBoysExmTotal|\s+Pass %|\s+Code Sub Name|$)~',
            $normalised,
            $statsMatches,
            PREG_SET_ORDER
        );

        foreach ($statsMatches as $match) {
            $code = $this->normaliseSubjectCode($match[1]);
            $name = trim(preg_replace('/\s+/', ' ', $match[2]) ?? '');

            if ($name === '' || is_numeric($name)) {
                continue;
            }

            if (isset($names[$code]) && stripos($names[$code], $name) === false) {
                $names[$code] .= ' / ' . $name;
            } else {
                $names[$code] = $name;
            }
        }

        if ($names !== []) {
            ksort($names);

            return $names;
        }

        preg_match_all('/\bAppeared\b/i', $normalised, $appearedMatches, PREG_OFFSET_CAPTURE);
        $appeared = $appearedMatches[0] ?? [];
        if ($appeared !== []) {
            $lastAppeared = $appeared[count($appeared) - 1];
            $normalised = substr($normalised, $lastAppeared[1] + strlen($lastAppeared[0]));
        }

        $end = stripos($normalised, 'Code Sub Name');
        if ($end !== false) {
            $normalised = substr($normalised, 0, $end);
        }

        $normalised = preg_replace('/__TR_POSITIONED_SUBJECT__.*$/', '', $normalised) ?? $normalised;

        preg_match_all(
            '~\b(' . self::SUBJECT_CODE . ')\s+(.+?)(?=\s+' . self::SUBJECT_CODE . '\s+|\s+GirlsBoysExmTotal|\s+Pass %|\s+Code Sub Name|$)~',
            $normalised,
            $matches,
            PREG_SET_ORDER
        );

        foreach ($matches as $match) {
            $code = $this->normaliseSubjectCode($match[1]);
            $name = trim(preg_replace('/\s+/', ' ', $match[2]) ?? '');
            $name = preg_replace('/\b[0-9]+\s+[0-9]+\s+[0-9]+\s+[0-9]+(?:\.[0-9]+)?\b/', '', $name) ?? $name;
            $name = trim(preg_replace('/\s+/', ' ', $name) ?? '');

            if ($name === '' || is_numeric($name)) {
                continue;
            }

            if (isset($names[$code]) && stripos($names[$code], $name) === false) {
                $names[$code] .= ' / ' . $name;
            } else {
                $names[$code] = $name;
            }
        }

        ksort($names);

        return $names;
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
        return preg_match('~^(?:ABS)?#?' . self::SUBJECT_CODE . '\b~', $line) === 1;
    }

    /**
     * @param array<int, string> $lines
     */
    private function isStudentTailStart(array $lines, int $index): bool
    {
        return isset($lines[$index + 1])
            && preg_match('/^' . self::ROLL_NUMBER . '$/', $lines[$index]) === 1
            && preg_match('/^[0-9]{8,}$/', $lines[$index + 1]) === 1;
    }

    /**
     * @param array<int, string> $lines
     */
    private function isTotalCreditsLine(array $lines, int $index): bool
    {
        return stripos($lines[$index], 'Total Credits') !== false
            || (
                strcasecmp($lines[$index], 'Total') === 0
                && isset($lines[$index + 1])
                && strcasecmp($lines[$index + 1], 'Credits') === 0
            )
            || (
                isset($lines[$index - 1])
                && stripos($lines[$index - 1], 'Total Credits') !== false
                && is_numeric($lines[$index])
            );
    }

    /**
     * @param array<int, string> $lines
     */
    private function parseTotalCredits(array $lines, int $index): ?float
    {
        if (preg_match('/Total Credits\s*:?\s*([0-9]+(?:\.[0-9]+)?)/i', $lines[$index], $match) === 1) {
            return (float) $match[1];
        }

        if (
            strcasecmp($lines[$index], 'Total') === 0
            && isset($lines[$index + 1])
            && strcasecmp($lines[$index + 1], 'Credits') === 0
        ) {
            for ($offset = 2; $offset <= 6; $offset++) {
                if (isset($lines[$index + $offset]) && is_numeric($lines[$index + $offset])) {
                    return (float) $lines[$index + $offset];
                }
            }
        }

        for ($offset = 1; $offset <= 4; $offset++) {
            if (isset($lines[$index + $offset]) && is_numeric($lines[$index + $offset])) {
                return (float) $lines[$index + $offset];
            }
        }

        if (isset($lines[$index - 1]) && stripos($lines[$index - 1], 'Total Credits') !== false && is_numeric($lines[$index])) {
            return (float) $lines[$index];
        }

        return null;
    }

    /**
     * @param array<int, string> $lines
     * @return array<string, mixed>|null
     */
    private function parseStudentTail(array $lines, int $index, ?float $totalCredits): ?array
    {
        if (!isset($lines[$index + 6])) {
            return null;
        }

        if (
            preg_match('/^' . self::ROLL_NUMBER . '$/', $lines[$index]) !== 1
            || preg_match('/^[0-9]{8,}$/', $lines[$index + 1]) !== 1
            || !in_array($lines[$index + 4], ['Male', 'Female'], true)
        ) {
            return null;
        }

        if (
            preg_match('/^([0-9]+)\s+([0-9]+(?:\.[0-9]+)?)$/', $lines[$index + 5], $marksAndSgpa) === 1
            && in_array($lines[$index + 6], ['Pass', 'Fail'], true)
            && isset($lines[$index + 7])
            && preg_match('/^([0-9]+)\s+([0-9]+(?:\.[0-9]+)?)\s+([0-9]+(?:\.[0-9]+)?)$/', $lines[$index + 7], $creditsAndCgpa) === 1
        ) {
            $tail = [
                'roll_number' => $lines[$index],
                'enrollment_number' => $lines[$index + 1],
                'applicant_name' => $lines[$index + 2],
                'mother_name' => $lines[$index + 3],
                'gender' => $lines[$index + 4],
                'mark_obtained' => (int) $marksAndSgpa[1],
                'sgpa' => (float) $marksAndSgpa[2],
                'result' => $lines[$index + 6],
                'earned_credits' => (float) $creditsAndCgpa[1],
                'egp' => (float) $creditsAndCgpa[2],
                'cgpa' => (float) $creditsAndCgpa[3],
                'line_count' => 8,
            ];

            return $this->tailLooksConsistent($tail, $totalCredits) ? $tail : null;
        }

        if (
            preg_match('/^([0-9]+(?:\.[0-9]+)?)\s+([0-9]+)\s+([0-9]+)\s+([0-9]+(?:\.[0-9]+)?)\s+([0-9]+(?:\.[0-9]+)?)$/', $lines[$index + 5], $metrics) === 1
            && in_array($lines[$index + 6], ['Pass', 'Fail'], true)
        ) {
            $tail = [
                'roll_number' => $lines[$index],
                'enrollment_number' => $lines[$index + 1],
                'applicant_name' => $lines[$index + 2],
                'mother_name' => $lines[$index + 3],
                'gender' => $lines[$index + 4],
                'sgpa' => (float) $metrics[1],
                'mark_obtained' => (int) $metrics[2],
                'earned_credits' => (float) $metrics[3],
                'cgpa' => (float) $metrics[4],
                'egp' => (float) $metrics[5],
                'result' => $lines[$index + 6],
                'line_count' => 7,
            ];

            return $this->tailLooksConsistent($tail, $totalCredits) ? $tail : null;
        }

        if (
            preg_match('/^([0-9]+(?:\.[0-9]+)?)\s+([0-9]+)\s+([0-9]+)\s+([0-9]+(?:\.[0-9]+)?)$/', $lines[$index + 5], $metrics) === 1
            && in_array($lines[$index + 6], ['Pass', 'Fail'], true)
            && isset($lines[$index + 7])
            && is_numeric($lines[$index + 7])
        ) {
            $tail = [
                'roll_number' => $lines[$index],
                'enrollment_number' => $lines[$index + 1],
                'applicant_name' => $lines[$index + 2],
                'mother_name' => $lines[$index + 3],
                'gender' => $lines[$index + 4],
                'sgpa' => (float) $metrics[1],
                'mark_obtained' => (int) $metrics[2],
                'earned_credits' => (float) $metrics[3],
                'cgpa' => (float) $lines[$index + 7],
                'egp' => (float) $metrics[4],
                'result' => $lines[$index + 6],
                'line_count' => 8,
            ];

            return $this->tailLooksConsistent($tail, $totalCredits) ? $tail : null;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $tail
     */
    private function tailLooksConsistent(array $tail, ?float $totalCredits): bool
    {
        $sgpa = $tail['sgpa'] ?? null;
        $markObtained = $tail['mark_obtained'] ?? null;
        $earnedCredits = $tail['earned_credits'] ?? null;
        $cgpa = $tail['cgpa'] ?? null;
        $egp = $tail['egp'] ?? null;

        if (
            !is_numeric($sgpa)
            || !is_numeric($markObtained)
            || !is_numeric($earnedCredits)
            || !is_numeric($cgpa)
            || !is_numeric($egp)
            || (float) $sgpa < 0
            || (float) $sgpa > 10
            || (float) $cgpa < 0
            || (float) $cgpa > 10
            || (int) $markObtained < 0
            || (int) $markObtained > 1000
            || (float) $earnedCredits < 0
            || (float) $egp < 0
        ) {
            return false;
        }

        if ($totalCredits === null || $totalCredits <= 0) {
            return true;
        }

        if ((float) $earnedCredits > $totalCredits + 0.01) {
            return false;
        }

        $rawSgpa = (float) $egp / $totalCredits;
        foreach ([round($rawSgpa, 2), round($rawSgpa, 1), floor($rawSgpa * 100) / 100, ceil($rawSgpa * 100) / 100] as $candidate) {
            if (abs($candidate - (float) $sgpa) <= 0.03) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, string> $subjectLines
     * @return array<int, array<string, mixed>>
     */
    private function parseSubjects(array $subjectLines): array
    {
        $subjects = [];
        $joined = implode(' ', $subjectLines);
        preg_match_all('~' . self::SUBJECT_TOKEN . '~', $joined, $codeMatches, PREG_OFFSET_CAPTURE);
        $codes = $codeMatches[0] ?? [];

        foreach ($codes as $position => $codeMatch) {
            $token = $codeMatch[0];
            preg_match('~(' . self::SUBJECT_CODE . ')$~', $token, $cleanCode);
            $code = $this->normaliseSubjectCode($cleanCode[1]);
            $segmentStart = $codeMatch[1] + strlen($token);
            $segmentEnd = isset($codes[$position + 1]) ? $codes[$position + 1][1] : strlen($joined);
            $segment = trim(substr($joined, $segmentStart, $segmentEnd - $segmentStart));
            preg_match('/(?<![A-Z])(' . self::GRADE . ')#?(\*\*|\*)?#?(?=ABS|[^A-Z]|$)/', $segment, $gradeMatch);
            preg_match_all('/([0-9]{1,3})(\*\*|\*)?/', $segment, $markMatches, PREG_SET_ORDER);

            $markTokens = array_slice($markMatches, 0, 2);
            $marks = array_map(static fn (array $mark): int => (int) $mark[1], $markTokens);
            $markers = array_map(static fn (array $mark): string => $mark[2] ?? '', $markTokens);
            $gradeMarker = $gradeMatch[2] ?? '';
            if ($gradeMarker !== '' && ($markers[0] ?? '') === '' && ($markers[1] ?? '') === '') {
                $markers[max(0, count($marks) - 1)] = $gradeMarker;
            }

            $subjects[] = [
                'code' => $code,
                'backlog' => str_contains($token, '#') || str_contains($segment, '#'),
                'component_1' => $marks[0] ?? null,
                'component_1_marker' => $markers[0] ?? '',
                'component_2' => $marks[1] ?? null,
                'component_2_marker' => $markers[1] ?? '',
                'absent' => stripos($token . ' ' . $segment, 'ABS') !== false,
                'total' => array_sum($marks),
                'grade' => $gradeMatch[1] ?? null,
                'raw' => trim($token . ' ' . $segment),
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
