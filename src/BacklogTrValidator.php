<?php

declare(strict_types=1);

namespace PdfValidator;

final class BacklogTrValidator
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
            'backlog_subject_count' => 0,
            'max_condonation_marks' => 0,
            'max_condonation_student' => '',
            'max_grace_subject_count' => 0,
            'max_grace_student' => '',
        ];

        foreach ($students as $student) {
            $graceCondo = $this->graceCondoSummary($config, (array) $student['subjects'], $student['mark_obtained'] ?? null);
            $checks = $this->validateStudent($config, $student, $subjectCredits, $graceCondo);
            $errorCount = count(array_filter($checks, static fn (array $check): bool => !$check['passed'] && $check['severity'] === 'error'));
            $warningCount = count(array_filter($checks, static fn (array $check): bool => !$check['passed'] && $check['severity'] === 'warning'));
            $summary['backlog_subject_count'] += count(array_filter((array) $student['subjects'], static fn (array $subject): bool => (bool) ($subject['backlog'] ?? false)));

            if (($student['result'] ?? '') === 'Pass') {
                $summary['passed_students']++;
            } else {
                $summary['failed_students']++;
            }

            $summary['issues'] += $errorCount;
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
                'passed' => $errorCount === 0 && $warningCount === 0,
            ];
        }

        usort($studentReports, static function (array $left, array $right): int {
            return self::rank($left) <=> self::rank($right)
                ?: strcmp((string) $left['student']['roll_number'], (string) $right['student']['roll_number']);
        });

        return [
            'summary' => $summary,
            'students' => $studentReports,
            'subject_credits' => $subjectCredits,
            'passed' => $summary['issues'] === 0 && $summary['warnings'] === 0,
        ];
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
        $subjects = (array) ($student['subjects'] ?? []);
        $computedMarkTotal = array_sum(array_map(static fn (array $subject): int => (int) ($subject['total'] ?? 0), $subjects));
        $computedResult = $this->computedResult($subjects, $student);
        $missingCreditSubjects = $this->missingCreditSubjects($subjects, $subjectCredits);
        $hasFullCreditMap = $missingCreditSubjects === [];
        $computedCredits = $hasFullCreditMap ? $this->computedCredits($subjects, $subjectCredits) : null;
        $computedEgp = $hasFullCreditMap ? $this->computedEgp($subjects, $subjectCredits, (array) $config['grade_points']) : null;
        $totalCredits = $student['total_credits'] ?? null;
        $computedSgpa = $computedEgp !== null && is_numeric($totalCredits) && (float) $totalCredits > 0 ? round($computedEgp / (float) $totalCredits, 2) : null;

        $checks = [
            $this->validateMarkTotal($student, $computedMarkTotal, $graceCondo),
            $this->check($computedResult === ($student['result'] ?? null), 'result', 'Attempted backlog subject grades should agree with overall result.', 'Calculated ' . $computedResult . '; printed ' . ($student['result'] ?? 'missing')),
            $this->check($subjectCredits !== [], 'credit-map', 'Subject-wise credits should be available from the backlog TR final page or the missing-credit entry form.', 'Available ' . count($subjectCredits) . ' subject credit entries.'),
            $this->check($hasFullCreditMap, 'credit-coverage', 'Full credit, EGP, and SGPA validation needs credits for every printed subject.', $hasFullCreditMap ? 'All printed subjects have credit entries.' : 'Missing credit entries for: ' . implode(', ', $missingCreditSubjects)),
            $this->check(!$hasFullCreditMap || $this->floatEquals($computedCredits, $student['earned_credits'] ?? null, 0.01), 'credits', 'Earned credits should equal subject credits from non-FF subjects.', 'Calculated ' . $this->formatNumber($computedCredits) . '; printed ' . $this->formatNumber($student['earned_credits'] ?? null)),
            $this->check(!$hasFullCreditMap || $this->floatEquals($computedEgp, $student['egp'] ?? null, (float) $config['egp_tolerance']), 'egp', 'EGP should equal grade point multiplied by subject credit for all printed subjects.', 'Calculated ' . $this->formatNumber($computedEgp) . '; printed ' . $this->formatNumber($student['egp'] ?? null), 'warning'),
            $this->check(!$hasFullCreditMap || ($computedSgpa !== null && $this->sgpaEquals((float) $computedEgp, (float) $totalCredits, $student['sgpa'] ?? null, (float) $config['sgpa_tolerance'])), 'sgpa', 'SGPA should equal EGP divided by page total credits.', 'Calculated ' . $this->formatNumber($computedSgpa) . ' using total credits ' . $this->formatNumber($totalCredits) . '; printed ' . $this->formatNumber($student['sgpa'] ?? null), 'warning'),
            $this->check(count(array_filter($subjects, static fn (array $subject): bool => (bool) ($subject['backlog'] ?? false))) > 0, 'backlog-marker', 'At least one subject should be marked with # in a backlog student record.', 'Backlog subject count is zero.'),
        ];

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
        $difference = is_numeric($printed) ? (int) $printed - $computedMarkTotal : null;
        $passed = $difference !== null
            && ($difference === 0 || (
                $difference > 0
                && $difference <= $graceCondo['max_allowed_adjustment']
                && $graceCondo['grace_subject_count'] <= $graceCondo['grace_max_subjects']
                && $graceCondo['condonation_subject_count'] <= $graceCondo['condonation_max_subjects']
            ));

        return $this->check($passed, 'marks', 'Mark Obt. should equal component marks plus valid grace/condonation marks.', 'Components ' . $computedMarkTotal . '; printed ' . ($printed ?? 'missing') . '; difference ' . ($difference ?? 'missing') . '; grace subjects ' . $graceCondo['grace_subject_count'] . '; condonation subjects ' . $graceCondo['condonation_subject_count'] . '; allowed adjustment ' . $graceCondo['max_allowed_adjustment']);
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
        $baseTotal = array_sum(array_map(static fn (array $subject): int => (int) ($subject['total'] ?? 0), $subjects));
        $difference = is_numeric($printedMark) ? max(0, (int) $printedMark - $baseTotal) : 0;

        foreach ($subjects as $subject) {
            $markers = [(string) ($subject['component_1_marker'] ?? ''), (string) ($subject['component_2_marker'] ?? '')];
            if (in_array('**', $markers, true)) {
                $condonationSubjects[] = (string) ($subject['code'] ?? '');
            } elseif (in_array('*', $markers, true)) {
                $graceSubjects[] = (string) ($subject['code'] ?? '');
            }
        }

        $graceCapacity = $graceSubjects !== [] ? (int) $config['grace_max_total_marks'] : 0;
        $condonationCapacity = $condonationSubjects !== [] ? (int) $config['condonation_max_marks'] : 0;

        return [
            'base_total' => $baseTotal,
            'printed_total' => is_numeric($printedMark) ? (int) $printedMark : null,
            'adjustment' => $difference,
            'grace_subjects' => $graceSubjects,
            'grace_subject_count' => count($graceSubjects),
            'grace_max_subjects' => (int) $config['grace_max_subjects'],
            'condonation_subjects' => $condonationSubjects,
            'condonation_subject_count' => count($condonationSubjects),
            'condonation_max_subjects' => (int) $config['condonation_max_subjects'],
            'inferred_condonation_marks' => $condonationSubjects !== [] ? min($condonationCapacity, max(0, $difference - min($difference, $graceCapacity))) : 0,
            'max_allowed_adjustment' => $graceCapacity + $condonationCapacity,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $subjects
     */
    /**
     * @param array<int, array<string, mixed>> $subjects
     * @param array<string, mixed> $student
     */
    private function computedResult(array $subjects, array $student): string
    {
        if (
            is_numeric($student['earned_credits'] ?? null)
            && is_numeric($student['total_credits'] ?? null)
            && (float) $student['total_credits'] > 0
        ) {
            return (float) $student['earned_credits'] >= (float) $student['total_credits'] - 0.01 ? 'Pass' : 'Fail';
        }

        $backlogSubjects = array_values(array_filter($subjects, static fn (array $subject): bool => (bool) ($subject['backlog'] ?? false)));
        $subjectsToCheck = $backlogSubjects !== [] ? $backlogSubjects : $subjects;

        foreach ($subjectsToCheck as $subject) {
            if (($subject['grade'] ?? null) === 'FF') {
                return 'Fail';
            }
        }

        return 'Pass';
    }

    /**
     * @param array<int, array<string, mixed>> $subjects
     * @param array<string, float> $subjectCredits
     */
    private function computedCredits(array $subjects, array $subjectCredits): float
    {
        $credits = 0.0;
        foreach ($subjects as $subject) {
            if (($subject['grade'] ?? null) !== 'FF') {
                $credits += (float) ($subjectCredits[(string) ($subject['code'] ?? '')] ?? 0);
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
            $egp += (float) ($subjectCredits[(string) ($subject['code'] ?? '')] ?? 0) * (float) ($gradePoints[(string) ($subject['grade'] ?? '')] ?? 0);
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
        $knownGrades = array_merge((array) $config['passing_grades'], (array) $config['failing_grades']);
        $code = (string) ($subject['code'] ?? '');
        $grade = $subject['grade'] ?? null;

        return $this->check(
            in_array($grade, $knownGrades, true)
                && (is_int($subject['component_1'] ?? null) || ($subject['absent'] ?? false))
                && (($subject['absent'] ?? false) === false || $grade === 'FF')
                && array_key_exists($code, $subjectCredits),
            'subject',
            'Subject entry should contain valid marks or ABS, a known grade, and subject credits.',
            ($subject['raw'] ?? '') . ' parsed as total ' . ($subject['total'] ?? 'missing') . '; credit ' . $this->formatNumber($subjectCredits[$code] ?? null)
        );
    }

    /**
     * @param array<int, array<string, mixed>> $subjects
     * @param array<string, float> $subjectCredits
     * @return array<int, string>
     */
    private function missingCreditSubjects(array $subjects, array $subjectCredits): array
    {
        $missing = [];

        foreach ($subjects as $subject) {
            $code = (string) ($subject['code'] ?? '');
            if ($code !== '' && !array_key_exists($code, $subjectCredits)) {
                $missing[$code] = true;
            }
        }

        return array_keys($missing);
    }

    /**
     * @return array<string, mixed>
     */
    private function check(bool $passed, string $code, string $message, string $detail, string $severity = 'error'): array
    {
        return compact('passed', 'code', 'message', 'detail', 'severity');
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
        foreach ([round($raw, 2), floor($raw * 100) / 100, ceil($raw * 100) / 100, round($raw, 1)] as $value) {
            if (abs($value - (float) $printed) <= $tolerance + 0.00001) {
                return true;
            }
        }

        return false;
    }

    private function formatNumber(mixed $value): string
    {
        return is_numeric($value) ? number_format((float) $value, 2) : 'missing';
    }

    /**
     * @param array<string, mixed> $report
     */
    private static function rank(array $report): int
    {
        foreach ((array) ($report['checks'] ?? []) as $check) {
            if (!($check['passed'] ?? false) && ($check['severity'] ?? 'error') === 'error') {
                return 0;
            }
        }

        foreach ((array) ($report['checks'] ?? []) as $check) {
            if (!($check['passed'] ?? false)) {
                return 1;
            }
        }

        return 2;
    }
}
