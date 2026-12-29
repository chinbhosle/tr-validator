<?php

declare(strict_types=1);

namespace PdfValidator;

final class TrValidator
{
    /**
     * @param array<string, mixed> $config
     * @param array<int, array<string, mixed>> $students
     * @param array<string, float> $subjectCredits
     * @return array<string, mixed>
     */
    public function validate(array $config, array $students, array $subjectCredits): array
    {
        $studentReports = [];
        $summary = [
            'students' => count($students),
            'passed_students' => 0,
            'failed_students' => 0,
            'issues' => 0,
            'warnings' => 0,
            'subject_credits' => count($subjectCredits),
            'max_condonation_marks' => 0,
            'max_condonation_student' => '',
            'max_grace_subject_count' => 0,
            'max_grace_student' => '',
        ];

        foreach ($students as $student) {
            $graceCondo = $this->graceCondoSummary($config, (array) ($student['subjects'] ?? []), $student['mark_obtained'] ?? null);
            $checks = $this->validateStudent($config, $student, $subjectCredits, $graceCondo);
            $issueCount = count(array_filter($checks, static fn (array $check): bool => !$check['passed']));
            $warningCount = count(array_filter($checks, static fn (array $check): bool => !$check['passed'] && $check['severity'] === 'warning'));

            if (($student['result'] ?? '') === 'Pass') {
                $summary['passed_students']++;
            } else {
                $summary['failed_students']++;
            }

            $summary['issues'] += $issueCount - $warningCount;
            $summary['warnings'] += $warningCount;

            if ($graceCondo['inferred_condonation_marks'] > $summary['max_condonation_marks']) {
                $summary['max_condonation_marks'] = $graceCondo['inferred_condonation_marks'];
                $summary['max_condonation_student'] = ($student['roll_number'] ?? '') . ' - ' . ($student['applicant_name'] ?? '');
            }

            if ($graceCondo['grace_subject_count'] > $summary['max_grace_subject_count']) {
                $summary['max_grace_subject_count'] = $graceCondo['grace_subject_count'];
                $summary['max_grace_student'] = ($student['roll_number'] ?? '') . ' - ' . ($student['applicant_name'] ?? '');
            }

            $studentReports[] = [
                'student' => $student,
                'checks' => $checks,
                'grace_condonation' => $graceCondo,
                'passed' => $issueCount === 0,
            ];
        }

        usort($studentReports, static function (array $left, array $right): int {
            $leftRank = self::studentReportRank($left);
            $rightRank = self::studentReportRank($right);

            if ($leftRank !== $rightRank) {
                return $leftRank <=> $rightRank;
            }

            return strcmp(
                (string) ($left['student']['roll_number'] ?? ''),
                (string) ($right['student']['roll_number'] ?? '')
            );
        });

        return [
            'summary' => $summary,
            'students' => $studentReports,
            'subject_credits' => $subjectCredits,
            'passed' => $summary['issues'] === 0,
        ];
    }

    /**
     * @param array<string, mixed> $studentReport
     */
    private static function studentReportRank(array $studentReport): int
    {
        $checks = (array) ($studentReport['checks'] ?? []);
        $hasWarning = false;

        foreach ($checks as $check) {
            if ($check['passed'] ?? false) {
                continue;
            }

            if (($check['severity'] ?? 'error') !== 'warning') {
                return 0;
            }

            $hasWarning = true;
        }

        return $hasWarning ? 1 : 2;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $student
     * @param array<string, float> $subjectCredits
     * @param array<string, mixed> $graceCondo
     * @return array<int, array<string, mixed>>
     */
    private function validateStudent(array $config, array $student, array $subjectCredits, array $graceCondo): array
    {
        $checks = [];
        $subjects = (array) ($student['subjects'] ?? []);
        $computedMarkTotal = $this->subjectMarkTotal($subjects);
        $computedResult = $this->computedResult($config, $subjects);
        $computedCredits = $this->computedCredits($config, $subjects, $subjectCredits);
        $computedEgp = $this->computedEgp($subjects, $subjectCredits, (array) $config['grade_points']);
        $totalCredits = $student['total_credits'] ?? null;
        $computedSgpa = is_numeric($totalCredits) && (float) $totalCredits > 0
            ? round($computedEgp / (float) $totalCredits, 2)
            : null;

        $checks[] = $this->validateMarkTotal($student, $computedMarkTotal, $graceCondo);

        $checks[] = $this->check(
            $computedResult === ($student['result'] ?? null),
            'result',
            'Subject grades should agree with overall result.',
            "Calculated {$computedResult}; printed " . ($student['result'] ?? 'missing')
        );

        $checks[] = $this->check(
            $subjectCredits !== [],
            'credit-map',
            'Subject-wise credits should be extracted from the TR PDF.',
            'Extracted ' . count($subjectCredits) . ' subject credit entries.'
        );

        $checks[] = $this->check(
            $this->floatEquals($computedCredits, $student['earned_credits'] ?? null, 0.01),
            'credits',
            'Earned credits should equal PDF subject credits from passed subjects.',
            'Calculated ' . $this->formatNumber($computedCredits) . '; printed ' . $this->formatNumber($student['earned_credits'] ?? null)
        );

        $checks[] = $this->check(
            $this->floatEquals($computedEgp, $student['egp'] ?? null, (float) $config['egp_tolerance']),
            'egp',
            'EGP should equal grade point multiplied by subject credits.',
            'Calculated ' . $this->formatNumber($computedEgp) . '; printed ' . $this->formatNumber($student['egp'] ?? null),
            'warning'
        );

        $checks[] = $this->check(
            $computedSgpa !== null && $this->sgpaEquals($computedEgp, (float) $totalCredits, $student['sgpa'] ?? null, (float) $config['sgpa_tolerance']),
            'sgpa',
            'SGPA should equal EGP divided by page total credits.',
            'Calculated ' . $this->formatNumber($computedSgpa) . ' using total credits '
                . $this->formatNumber($totalCredits) . '; printed ' . $this->formatNumber($student['sgpa'] ?? null),
            'warning'
        );

        foreach ($subjects as $subject) {
            $checks[] = $this->validateSubject($config, $subject, $subjectCredits);
        }

        return $checks;
    }

    /**
     * @param array<string, mixed> $student
     * @param array<string, mixed> $graceCondo
     * @return array<string, mixed>
     */
    private function validateMarkTotal(array $student, int $computedMarkTotal, array $graceCondo): array
    {
        $printed = $student['mark_obtained'] ?? null;
        if (!is_numeric($printed)) {
            return $this->check(false, 'marks', 'Mark Obt. should be numeric.', 'Printed mark is missing.');
        }

        $difference = (int) $printed - $computedMarkTotal;
        $passed = $difference === 0 || (
            $difference > 0
            && $difference <= $graceCondo['max_allowed_adjustment']
            && $graceCondo['grace_subject_count'] <= $graceCondo['grace_max_subjects']
            && $graceCondo['condonation_subject_count'] <= $graceCondo['condonation_max_subjects']
        );

        return $this->check(
            $passed,
            'marks',
            'Mark Obt. should equal component marks plus valid grace/condonation marks.',
            'Components ' . $computedMarkTotal
                . '; printed ' . $printed
                . '; difference ' . $difference
                . '; grace subjects ' . $graceCondo['grace_subject_count']
                . '; condonation subjects ' . $graceCondo['condonation_subject_count']
                . '; allowed adjustment ' . $graceCondo['max_allowed_adjustment']
        );
    }

    /**
     * @param array<string, mixed> $config
     * @param array<int, array<string, mixed>> $subjects
     * @return array<string, mixed>
     */
    private function graceCondoSummary(array $config, array $subjects, mixed $printedMark): array
    {
        $graceSubjects = [];
        $condonationSubjects = [];
        $baseTotal = $this->subjectMarkTotal($subjects);
        $difference = is_numeric($printedMark) ? max(0, (int) $printedMark - $baseTotal) : 0;

        foreach ($subjects as $subject) {
            $markers = [
                (string) ($subject['component_1_marker'] ?? ''),
                (string) ($subject['component_2_marker'] ?? ''),
            ];

            if (in_array('**', $markers, true)) {
                $condonationSubjects[] = (string) ($subject['code'] ?? '');
            } elseif (in_array('*', $markers, true)) {
                $graceSubjects[] = (string) ($subject['code'] ?? '');
            }
        }

        $graceCapacity = count($graceSubjects) > 0 ? (int) $config['grace_max_total_marks'] : 0;
        $condonationMaxMarks = (int) $config['condonation_max_marks'];
        $inferredCondonation = count($condonationSubjects) > 0
            ? min($condonationMaxMarks, max(0, $difference - min($difference, $graceCapacity)))
            : 0;

        return [
            'base_total' => $baseTotal,
            'printed_total' => is_numeric($printedMark) ? (int) $printedMark : null,
            'adjustment' => $difference,
            'grace_subjects' => $graceSubjects,
            'grace_subject_count' => count($graceSubjects),
            'grace_max_subjects' => (int) $config['grace_max_subjects'],
            'grace_capacity' => $graceCapacity,
            'condonation_subjects' => $condonationSubjects,
            'condonation_subject_count' => count($condonationSubjects),
            'condonation_max_subjects' => (int) $config['condonation_max_subjects'],
            'condonation_capacity' => count($condonationSubjects) > 0 ? $condonationMaxMarks : 0,
            'inferred_condonation_marks' => $inferredCondonation,
            'max_allowed_adjustment' => $graceCapacity + (count($condonationSubjects) > 0 ? $condonationMaxMarks : 0),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $subjects
     */
    private function subjectMarkTotal(array $subjects): int
    {
        return array_sum(array_map(static fn (array $subject): int => (int) ($subject['total'] ?? 0), $subjects));
    }

    /**
     * @param array<string, mixed> $config
     * @param array<int, array<string, mixed>> $subjects
     */
    private function computedResult(array $config, array $subjects): string
    {
        $failingGrades = (array) $config['failing_grades'];

        foreach ($subjects as $subject) {
            if (in_array($subject['grade'] ?? null, $failingGrades, true)) {
                return 'Fail';
            }
        }

        return 'Pass';
    }

    /**
     * @param array<string, mixed> $config
     * @param array<int, array<string, mixed>> $subjects
     * @param array<string, float> $subjectCredits
     */
    private function computedCredits(array $config, array $subjects, array $subjectCredits): float
    {
        $credits = 0.0;
        $failingGrades = (array) $config['failing_grades'];

        foreach ($subjects as $subject) {
            $code = (string) ($subject['code'] ?? '');
            if (!in_array($subject['grade'] ?? null, $failingGrades, true)) {
                $credits += (float) ($subjectCredits[$code] ?? 0.0);
            }
        }

        return $credits;
    }

    /**
     * @param array<int, array<string, mixed>> $subjects
     * @param array<string, float> $subjectCredits
     * @param array<string, float> $gradePoints
     */
    private function computedEgp(array $subjects, array $subjectCredits, array $gradePoints): float
    {
        $egp = 0.0;

        foreach ($subjects as $subject) {
            $code = (string) ($subject['code'] ?? '');
            $grade = (string) ($subject['grade'] ?? '');
            $egp += (float) ($subjectCredits[$code] ?? 0.0) * (float) ($gradePoints[$grade] ?? 0.0);
        }

        return $egp;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $subject
     * @param array<string, float> $subjectCredits
     * @return array<string, mixed>
     */
    private function validateSubject(array $config, array $subject, array $subjectCredits): array
    {
        $passingGrades = (array) $config['passing_grades'];
        $failingGrades = (array) $config['failing_grades'];
        $knownGrades = array_merge($passingGrades, $failingGrades);
        $grade = $subject['grade'] ?? null;
        $code = (string) ($subject['code'] ?? '');

        return $this->check(
            in_array($grade, $knownGrades, true)
                && (
                    (
                        is_int($subject['component_1'] ?? null)
                        && is_int($subject['component_2'] ?? null)
                    )
                    || is_int($subject['component_1'] ?? null)
                    || (
                        ($subject['grade'] ?? null) === 'FF'
                        && ($subject['component_1'] ?? null) === null
                        && ($subject['component_2'] ?? null) === null
                    )
                    || ($subject['absent'] ?? false)
                )
                && (($subject['absent'] ?? false) === false || $grade === 'FF')
                && array_key_exists($code, $subjectCredits),
            'subject',
            'Subject entry should contain valid marks or ABS, a known grade, and PDF-derived credits.',
            ($subject['raw'] ?? '') . ' parsed as total ' . ($subject['total'] ?? 'missing')
                . '; credit ' . $this->formatNumber($subjectCredits[$code] ?? null)
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function check(bool $passed, string $code, string $message, string $detail, string $severity = 'error'): array
    {
        return [
            'passed' => $passed,
            'code' => $code,
            'message' => $message,
            'detail' => $detail,
            'severity' => $severity,
        ];
    }

    private function floatEquals(mixed $left, mixed $right, float $tolerance): bool
    {
        return is_numeric($left) && is_numeric($right) && abs((float) $left - (float) $right) <= $tolerance;
    }

    private function sgpaEquals(float $egp, float $totalCredits, mixed $printed, float $tolerance): bool
    {
        if (!is_numeric($printed) || $totalCredits <= 0) {
            return false;
        }

        $raw = $egp / $totalCredits;
        $printed = (float) $printed;
        $acceptedValues = [
            round($raw, 2),
            floor($raw * 100) / 100,
            ceil($raw * 100) / 100,
            round($raw, 1),
        ];

        foreach ($acceptedValues as $value) {
            if (abs($value - $printed) <= $tolerance + 0.00001) {
                return true;
            }
        }

        return false;
    }

    private function formatNumber(mixed $value): string
    {
        return is_numeric($value) ? number_format((float) $value, 2) : 'missing';
    }
}
