<?php

declare(strict_types=1);

namespace PdfValidator;

final class TrParser
{
    private const SIMPLE_SUBJECT_CODE = '(?:CSE[0-9]{3}|(?:ETC|EPS|MCS|MET|MEPP|AI|CE|CS|EE|ET|ME|ML)(?:[0-9]{3}[A-Z]{2,4}[0-9]{2}|[0-9]{3,5}))';
    private const BUSINESS_SUBJECT_CODE = 'MBA\s*[A-Z]{1,2}\s*/\s*[0-9]{4}|MBA\s*[0-9]{3}|(?:25)?MCA\s*[0-9]{3,5}';
    private const SUBJECT_CODE = '(?:' . self::BUSINESS_SUBJECT_CODE . '|' . self::SIMPLE_SUBJECT_CODE . ')';
    private const ROLL_NUMBER = '[A-Z]{2,5}[0-9]{2}[A-Z]?[0-9]+';
    private const GRADE = 'AA|AB|BA|BB|CA|CB|CC|FF';

    /**
     * @return array{students: array<int, array<string, mixed>>, subject_credits: array<string, float>, subject_names: array<string, string>, skipped_lines: array<int, string>}
     */
    public function parse(string $text): array
    {
        $lines = $this->normaliseLines($text);
        $subjectCredits = $this->parseSubjectCredits($text);
        $subjectNames = $this->parseSubjectNames($text);
        $positionedSgpa = $this->parsePositionedSgpaHints($lines);
        $positionedSubjects = $this->parsePositionedSubjectHints($lines);
        $students = [];
        $skippedLines = [];
        $currentTotalCredits = null;
        $index = 0;

        while ($index < count($lines)) {
            if ($this->isTotalCreditsLine($lines, $index)) {
                $currentTotalCredits = $this->parseTotalCredits($lines, $index);
                $index++;
                continue;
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

            if (!$this->hasStudentTail($lines, $index)) {
                $compactStudent = $this->parseCompactMtechStudent($subjectLines, $lines, $index, $currentTotalCredits);
                if ($compactStudent !== null) {
                    $students[] = $compactStudent['student'];
                    $index += $compactStudent['line_count'];
                    continue;
                }

                $skippedLines[] = implode(' | ', $subjectLines);
                continue;
            }

            $tail = $this->parseStudentTail($lines, $index);
            $sgpa = $tail['sgpa'] ?? null;
            if ($sgpa === null && isset($positionedSgpa[$tail['roll_number']])) {
                $sgpa = $positionedSgpa[$tail['roll_number']];
            }

            $subjects = $this->parseSubjects($subjectLines, $subjectCredits);
            if (
                isset($positionedSubjects[$tail['roll_number']])
                && $subjectCredits !== []
                && count($positionedSubjects[$tail['roll_number']]) >= count($subjectCredits)
            ) {
                $positionedParsedSubjects = $this->parseSubjects($positionedSubjects[$tail['roll_number']], $subjectCredits);
                if ($this->missingGradeCount($positionedParsedSubjects) < $this->missingGradeCount($subjects)) {
                    $subjects = $positionedParsedSubjects;
                }
            }

            $students[] = [
                'roll_number' => $tail['roll_number'],
                'applicant_name' => $tail['applicant_name'],
                'mother_name' => $this->parseMotherName($tail['mother_enrollment']),
                'enrollment_number' => $this->parseEnrollmentNumber($tail['mother_enrollment']),
                'gender' => $tail['gender'],
                'subjects' => $subjects,
                'subject_credits' => $subjectCredits,
                'mark_obtained' => $tail['mark_obtained'],
                'out_of' => null,
                'result' => $tail['result'],
                'sgpa' => $sgpa,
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
     * @return array<string, float>
     */
    private function parseSubjectCredits(string $text): array
    {
        $normalised = $this->normaliseSubjectCodeSplits(trim(preg_replace('/\s+/', ' ', $text) ?? ''));
        $credits = [];

        preg_match_all('~\[([0-9]+(?:\.[0-9]+)?)\]\s*(' . self::SUBJECT_CODE . ')\b~', $normalised, $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            $credits[$this->normaliseSubjectCode($match[2])] = (float) $match[1];
        }

        if ($credits === []) {
            $statisticsText = $this->statisticsText($normalised);
            foreach ($this->parseStatisticsSubjectRows($statisticsText) as $row) {
                $credits[$row['code']] = $row['credit'];
            }
        }

        ksort($credits);

        return $credits;
    }

    /**
     * @return array<string, string>
     */
    private function parseSubjectNames(string $text): array
    {
        $normalised = $this->normaliseSubjectCodeSplits(trim(preg_replace('/\s+/', ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? ''));
        $names = [];

        preg_match_all(
            '~\[([0-9]+(?:\.[0-9]+)?)\]\s*(' . self::SUBJECT_CODE . ')\s+(.+?)(?=\s+\[[0-9]+(?:\.[0-9]+)?\]\s*' . self::SUBJECT_CODE . '\b|\s+Code\b|\s+Page No\.|\s+Total Credits\b|$)~i',
            $normalised,
            $matches,
            PREG_SET_ORDER
        );

        foreach ($matches as $match) {
            $name = trim(preg_replace('/\s+/', ' ', $match[3]) ?? '');
            if ($name !== '' && !is_numeric($name)) {
                $names[$this->normaliseSubjectCode($match[2])] = $name;
            }
        }

        if ($names === []) {
            $statisticsText = $this->statisticsText($normalised);
            foreach ($this->parseStatisticsSubjectRows($statisticsText) as $row) {
                $name = $row['name'];
                if ($name !== '' && !is_numeric($name)) {
                    $names[$row['code']] = $name;
                }
            }
        }

        ksort($names);

        return $names;
    }

    /**
     * @return array{name: string, credit: float}
     */
    private function splitStatisticsNameAndCredit(string $name, string $creditText): array
    {
        $name = trim(preg_replace('/\s+/', ' ', $name) ?? '');
        $creditText = trim($creditText);

        if (
            preg_match('/^[0-9]{3,}$/', $creditText) === 1
            && (int) substr($creditText, -2) > 0
            && (int) substr($creditText, -2) <= 30
        ) {
            $name = trim($name . ' ' . substr($creditText, 0, -2));
            $creditText = substr($creditText, -2);
        }

        return [
            'name' => $name,
            'credit' => (float) $creditText,
        ];
    }

    /**
     * @return array<int, array{code: string, name: string, credit: float}>
     */
    private function parseStatisticsSubjectRows(string $statisticsText): array
    {
        $rows = [];
        preg_match_all(
            '~(?:^|[^A-Z])(?:[0-9]+)?(' . self::SUBJECT_CODE . ')~',
            $statisticsText,
            $matches,
            PREG_OFFSET_CAPTURE
        );

        $codes = $matches[1] ?? [];
        foreach ($codes as $index => $codeMatch) {
            $code = $this->normaliseSubjectCode($codeMatch[0]);
            $segmentStart = $codeMatch[1] + strlen($codeMatch[0]);
            $segmentEnd = isset($codes[$index + 1]) ? $codes[$index + 1][1] : strlen($statisticsText);
            $segment = trim(substr($statisticsText, $segmentStart, $segmentEnd - $segmentStart));
            $segment = preg_replace('/\s+Subwise Statistics.*$/i', '', $segment) ?? $segment;
            $segment = preg_replace('/\s+Withheld Roll Number.*$/i', '', $segment) ?? $segment;
            $segment = preg_replace('/\s+Detained Students.*$/i', '', $segment) ?? $segment;

            if (preg_match('/^(.+?)([0-9]+(?:\.[0-9]+)?)(?:\s+[0-9]+(?:\.[0-9]+)?){3,4}\s*$/', $segment, $match) !== 1
                && preg_match('/^(.+?)([0-9]+(?:\.[0-9]+)?)\s*$/', $segment, $match) !== 1
            ) {
                continue;
            }

            $name = trim(preg_replace('/\s+/', ' ', $match[1]) ?? '');
            $credit = (float) $match[2];
            if ($name === '' || $credit <= 0 || $credit > 30) {
                continue;
            }

            $rows[] = [
                'code' => $code,
                'name' => $name,
                'credit' => $credit,
            ];
        }

        return $rows;
    }

    private function statisticsText(string $normalised): string
    {
        $normalised = preg_replace('/__TR_POSITIONED_.*$/', '', $normalised) ?? $normalised;
        $markers = [
            'RESULT STATISTICS FOR THE COLLEGE',
            'Subwise Statistics Of Appeared And Pass %',
            'GirlsBoysExmTotal',
        ];

        foreach ($markers as $marker) {
            $position = stripos($normalised, $marker);
            if ($position !== false) {
                $statisticsText = substr($normalised, $position);
                $end = stripos($statisticsText, 'Subwise Statistics Of Appeared', 1);
                if ($end !== false) {
                    $statisticsText = substr($statisticsText, 0, $end);
                }

                return $statisticsText;
            }
        }

        return '';
    }

    /**
     * @param array<int, string> $lines
     * @return array<string, float>
     */
    private function parsePositionedSgpaHints(array $lines): array
    {
        $sgpa = [];

        foreach ($lines as $line) {
            if (preg_match('/^__TR_POSITIONED_SGPA__\s+(' . self::ROLL_NUMBER . ')\s+([0-9]\.[0-9]{1,2})$/', $line, $match) === 1) {
                $sgpa[$match[1]] = (float) $match[2];
            }
        }

        return $sgpa;
    }

    /**
     * @param array<int, string> $lines
     * @return array<string, array<int, string>>
     */
    private function parsePositionedSubjectHints(array $lines): array
    {
        $subjects = [];

        foreach ($lines as $line) {
            if (preg_match('~^__TR_POSITIONED_SUBJECT__\s+(' . self::ROLL_NUMBER . ')\s+(' . self::SUBJECT_CODE . ')\s*(.*)$~', $line, $match) === 1) {
                $subjects[$match[1]][] = trim($this->normaliseSubjectCode($match[2]) . ' ' . $match[3]);
            }
        }

        return $subjects;
    }

    /**
     * @param array<int, string> $lines
     */
    private function isTotalCreditsLine(array $lines, int $index): bool
    {
        $line = $lines[$index];

        return stripos($line, 'Total Credits') !== false
            || (
                isset($lines[$index - 1])
                && stripos($lines[$index - 1], 'Total Credits') !== false
                && is_numeric($line)
            );
    }

    /**
     * @param array<int, string> $lines
     */
    private function parseTotalCredits(array $lines, int $index): ?float
    {
        $line = $lines[$index];

        if (preg_match('/Total Credits\s*:?\s*([0-9]+(?:\.[0-9]+)?)/i', $line, $match) === 1) {
            return (float) $match[1];
        }

        if (stripos($line, 'Total Credits') !== false) {
            for ($offset = 1; $offset <= 6; $offset++) {
                if (isset($lines[$index + $offset]) && is_numeric($lines[$index + $offset])) {
                    return (float) $lines[$index + $offset];
                }
            }
        }

        if (isset($lines[$index - 1]) && stripos($lines[$index - 1], 'Total Credits') !== false && is_numeric($line)) {
            return (float) $line;
        }

        return null;
    }

    /**
     * @param array<int, string> $lines
     */
    private function hasStudentTail(array $lines, int $index): bool
    {
        return $this->parseStudentTail($lines, $index) !== null;
    }

    /**
     * @param array<int, string> $lines
     * @return array<string, mixed>|null
     */
    private function parseStudentTail(array $lines, int $index): ?array
    {
        if (!isset($lines[$index + 7])) {
            return null;
        }

        $commonValid = preg_match('/^' . self::ROLL_NUMBER . '$/', $lines[$index + 2]) === 1
            && in_array($lines[$index + 3], ['Male', 'Female'], true)
            && is_numeric($lines[$index + 4]);

        if (!$commonValid) {
            return null;
        }

        if (
            isset($lines[$index + 8])
            && is_numeric($lines[$index + 5])
            && in_array($lines[$index + 6], ['Pass', 'Fail'], true)
            && is_numeric($lines[$index + 7])
            && preg_match('/^[0-9]+(?:\.[0-9]+)?\s+[0-9]+(?:\.[0-9]+)?$/', $lines[$index + 8]) === 1
        ) {
            [$earnedCredits, $egp] = $this->parseCreditsAndEgp($lines[$index + 8]);

            return [
                'applicant_name' => $lines[$index],
                'mother_enrollment' => $lines[$index + 1],
                'roll_number' => $lines[$index + 2],
                'gender' => $lines[$index + 3],
                'mark_obtained' => $this->toInt($lines[$index + 4]),
                'sgpa' => $this->toFloat($lines[$index + 5]),
                'result' => $lines[$index + 6],
                'cgpa' => $this->toFloat($lines[$index + 7]),
                'earned_credits' => $earnedCredits,
                'egp' => $egp,
                'line_count' => 9,
            ];
        }

        if (
            in_array($lines[$index + 5], ['Pass', 'Fail'], true)
            && is_numeric($lines[$index + 6])
            && preg_match('/^[0-9]+(?:\.[0-9]+)?\s+[0-9]+(?:\.[0-9]+)?$/', $lines[$index + 7]) === 1
        ) {
            [$earnedCredits, $egp] = $this->parseCreditsAndEgp($lines[$index + 7]);

            return [
                'applicant_name' => $lines[$index],
                'mother_enrollment' => $lines[$index + 1],
                'roll_number' => $lines[$index + 2],
                'gender' => $lines[$index + 3],
                'mark_obtained' => $this->toInt($lines[$index + 4]),
                'sgpa' => null,
                'result' => $lines[$index + 5],
                'cgpa' => $this->toFloat($lines[$index + 6]),
                'earned_credits' => $earnedCredits,
                'egp' => $egp,
                'line_count' => 8,
            ];
        }

        if (
            is_numeric($lines[$index + 5])
            && in_array($lines[$index + 6], ['Pass', 'Fail'], true)
            && preg_match('/^[0-9]+(?:\.[0-9]+)?\s+[0-9]+(?:\.[0-9]+)?$/', $lines[$index + 7]) === 1
        ) {
            [$earnedCredits, $egp] = $this->parseCreditsAndEgp($lines[$index + 7]);

            return [
                'applicant_name' => $lines[$index],
                'mother_enrollment' => $lines[$index + 1],
                'roll_number' => $lines[$index + 2],
                'gender' => $lines[$index + 3],
                'mark_obtained' => $this->toInt($lines[$index + 4]),
                'sgpa' => $this->toFloat($lines[$index + 5]),
                'result' => $lines[$index + 6],
                'cgpa' => null,
                'earned_credits' => $earnedCredits,
                'egp' => $egp,
                'line_count' => 8,
            ];
        }

        return null;
    }

    /**
     * @param array<int, string> $subjectLines
     * @param array<int, string> $lines
     * @return array{student: array<string, mixed>, line_count: int}|null
     */
    private function parseCompactMtechStudent(array $subjectLines, array $lines, int $index, ?float $totalCredits): ?array
    {
        if (count($subjectLines) !== 1 || !isset($lines[$index + 7])) {
            return null;
        }

        if (
            preg_match(
                '~^(' . self::SUBJECT_CODE . ')\s+([0-9]{1,3})(\*\*|\*)?\s+([0-9]{1,3})(\*\*|\*)?(' . self::GRADE . ')(\*\*|\*)?(.+)$~',
                $subjectLines[0],
                $subjectMatch
            ) !== 1
            || preg_match('/^' . self::ROLL_NUMBER . '$/', $lines[$index + 1]) !== 1
            || !in_array($lines[$index + 2], ['Male', 'Female'], true)
            || !is_numeric($lines[$index + 3])
            || !is_numeric($lines[$index + 4])
            || !in_array($lines[$index + 5], ['Pass', 'Fail'], true)
            || !is_numeric($lines[$index + 6])
            || preg_match('/^[0-9]+(?:\.[0-9]+)?\s+[0-9]+(?:\.[0-9]+)?$/', $lines[$index + 7]) !== 1
        ) {
            return null;
        }

        [$earnedCredits, $egp] = $this->parseCreditsAndEgp($lines[$index + 7]);
        $component1Marker = $subjectMatch[3] ?? '';
        $component2Marker = $subjectMatch[5] ?? '';
        $gradeMarker = $subjectMatch[7] ?? '';
        if ($gradeMarker !== '' && $component1Marker === '' && $component2Marker === '') {
            $component2Marker = $gradeMarker;
        }

        $subject = [
            'code' => $this->normaliseSubjectCode($subjectMatch[1]),
            'component_1' => (int) $subjectMatch[2],
            'component_1_marker' => $component1Marker,
            'component_2' => (int) $subjectMatch[4],
            'component_2_marker' => $component2Marker,
            'absent' => preg_match('/(?:^|[^A-Z])ABS(?:[^A-Z]|$)/i', $subjectLines[0]) === 1,
            'total' => (int) $subjectMatch[2] + (int) $subjectMatch[4],
            'grade' => $subjectMatch[6],
            'raw' => trim($subjectLines[0]),
        ];

        return [
            'student' => [
                'roll_number' => $lines[$index + 1],
                'applicant_name' => trim($subjectMatch[8]),
                'mother_name' => $this->parseMotherName($lines[$index]),
                'enrollment_number' => $this->parseEnrollmentNumber($lines[$index]),
                'gender' => $lines[$index + 2],
                'subjects' => [$subject],
                'subject_credits' => [],
                'mark_obtained' => $this->toInt($lines[$index + 3]),
                'out_of' => null,
                'result' => $lines[$index + 5],
                'sgpa' => $this->toFloat($lines[$index + 4]),
                'cgpa' => $this->toFloat($lines[$index + 6]),
                'total_credits' => $totalCredits,
                'earned_credits' => $earnedCredits,
                'egp' => $egp,
            ],
            'line_count' => 8,
        ];
    }

    /**
     * @param array<int, string> $subjectLines
     * @return array<int, array<string, mixed>>
     */
    private function parseSubjects(array $subjectLines, array $subjectCredits): array
    {
        $subjects = [];
        $joined = implode(' ', $subjectLines);
        $codePattern = $this->subjectCodePattern($subjectCredits);
        preg_match_all('~' . $codePattern . '~', $joined, $codeMatches, PREG_OFFSET_CAPTURE);
        $codes = $codeMatches[0] ?? [];

        foreach ($codes as $position => $codeMatch) {
            $rawCode = $codeMatch[0];
            $code = $this->normaliseSubjectCode($rawCode);
            $segmentStart = $codeMatch[1] + strlen($rawCode);
            $segmentEnd = isset($codes[$position + 1]) ? $codes[$position + 1][1] : strlen($joined);
            $segment = trim(substr($joined, $segmentStart, $segmentEnd - $segmentStart));
            preg_match('/(?<![A-Z])(' . self::GRADE . ')(?=ABS|[^A-Z]|$)/', $segment, $gradeMatch);
            preg_match_all('/([0-9]{1,3})(\*\*|\*)?/', $segment, $markMatches, PREG_SET_ORDER);

            $markTokens = $markMatches;
            $marks = array_map(static fn (array $mark): int => (int) $mark[1], $markTokens);
            $markers = array_map(static fn (array $mark): string => $mark[2] ?? '', $markTokens);
            $component1Marker = $markers[0] ?? '';
            $component2Marker = $markers[1] ?? '';
            if ($component2Marker === '') {
                foreach (array_slice($markers, 2) as $marker) {
                    if ($marker !== '') {
                        $component2Marker = $marker;
                        break;
                    }
                }
            }

            $subjects[] = [
                'code' => $code,
                'component_1' => $marks[0] ?? null,
                'component_1_marker' => $component1Marker,
                'component_2' => $marks[1] ?? null,
                'component_2_marker' => $component2Marker,
                'absent' => stripos($segment, 'ABS') !== false,
                'total' => array_sum($marks),
                'grade' => $gradeMatch[1] ?? null,
                'raw' => $code . ' ' . $segment,
            ];
        }

        return $subjects;
    }

    /**
     * @param array<int, array<string, mixed>> $subjects
     */
    private function missingGradeCount(array $subjects): int
    {
        return count(array_filter(
            $subjects,
            static fn (array $subject): bool => ($subject['grade'] ?? null) === null
        ));
    }

    /**
     * @param array<string, float> $subjectCredits
     */
    private function subjectCodePattern(array $subjectCredits): string
    {
        $prefix = '(?:(?<![A-Z])|(?<=AA)|(?<=AB)|(?<=BA)|(?<=BB)|(?<=CA)|(?<=CB)|(?<=CC)|(?<=FF))';
        return $prefix . self::SUBJECT_CODE . '\b';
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

    /**
     * @return array{0: float|null, 1: float|null}
     */
    private function parseCreditsAndEgp(string $value): array
    {
        preg_match_all('/[0-9]+(?:\.[0-9]+)?/', $value, $matches);
        $numbers = $matches[0] ?? [];

        return [
            isset($numbers[0]) ? (float) $numbers[0] : null,
            isset($numbers[1]) ? (float) $numbers[1] : null,
        ];
    }

    private function toInt(string $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private function toFloat(string $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    private function normaliseSubjectCode(string $code): string
    {
        $code = trim(preg_replace('/\s+/', ' ', $code) ?? $code);
        $code = preg_replace('/\s*\/\s*/', '/', $code) ?? $code;
        $code = preg_replace('/^(MBA|MCA)\s+([0-9]{3})$/', '$1$2', $code) ?? $code;
        $code = preg_replace('/^MBA\s*([A-Z]{1,2}\/[0-9]{4})$/', 'MBA $1', $code) ?? $code;

        return $code;
    }

    private function normaliseSubjectCodeSplits(string $text): string
    {
        $text = preg_replace('/\b((?:ETC|EPS|MCS|MET|MEPP|AI|CE|CS|EE|ET|ME|ML)[0-9]{3}[A-Z]{2,4}[0-9])\s+([0-9])\b/', '$1$2', $text) ?? $text;
        $text = preg_replace('/\b((?:ETC|EPS|MCS|MET|MEPP|AI|CE|CS|EE|ET|ME|ML)[0-9]{3}[A-Z]{2,4})\s+([0-9]{2})\b/', '$1$2', $text) ?? $text;

        return $text;
    }
}
