<?php

declare(strict_types=1);

namespace PdfValidator;

final class ProvisionalTrValidator
{
    /**
     * @param array<string, mixed> $config
     * @param array<int, array<string, mixed>> $students
     * @param array<int, string> $subjectCodes
     * @return array<string, mixed>
     */
    public function validate(array $config, array $students, array $subjectCodes): array
    {
        $studentReports = [];
        $summary = [
            'students' => count($students),
            'passed_students' => 0,
            'failed_students' => 0,
            'issues' => 0,
            'warnings' => 0,
            'subject_count' => count($subjectCodes),
            'revaluation_subject_count' => 0,
            'max_condonation_marks' => 0,
            'max_condonation_student' => '',
            'max_grace_subject_count' => 0,
            'max_grace_student' => '',
        ];

        foreach ($students as $student) {
            $graceCondo = $this->graceCondoSummary($config, (array) $student['subjects'], $student['mark_obtained'] ?? null);
            $checks = $this->validateStudent($config, $student, $graceCondo);
            $summary['revaluation_subject_count'] += count(array_filter(
                (array) ($student['subjects'] ?? []),
                static fn (array $subject): bool => (bool) ($subject['revaluation'] ?? false)
            ));
            $errorCount = count(array_filter(
                $checks,
                static fn (array $check): bool => !$check['passed'] && $check['severity'] === 'error'
            ));
            $warningCount = count(array_filter(
                $checks,
                static fn (array $check): bool => !$check['passed'] && $check['severity'] === 'warning'
            ));

            if (($student['result'] ?? '') === 'Pass') {
                $summary['passed_students']++;
            } else {
                $summary['failed_students']++;
            }

            $summary['issues'] += $errorCount;
            $summary['warnings'] += $warningCount;

            if ($graceCondo['inferred_condonation_marks'] > $summary['max_condonation_marks']) {
                $summary['max_condonation_marks'] = $graceCondo['inferred_condonation_marks'];
                $summary['max_condonation_student'] = $this->studentLabel($student);
            }

            if ($graceCondo['grace_subject_count'] > $summary['max_grace_subject_count']) {
                $summary['max_grace_subject_count'] = $graceCondo['grace_subject_count'];
                $summary['max_grace_student'] = $this->studentLabel($student);
            }

            $studentReports[] = [
                'student' => $student,
                'checks' => $checks,
                'grace_condonation' => $graceCondo,
                'passed' => $errorCount === 0 && $warningCount === 0,
            ];
        }

        usort($studentReports, static function (array $left, array $right): int {
            $leftRank = self::studentReportRank($left);
            $rightRank = self::studentReportRank($right);

            return $leftRank !== $rightRank
                ? $leftRank <=> $rightRank
                : strcmp((string) $left['student']['roll_number'], (string) $right['student']['roll_number']);
        });

        return [
            'summary' => $summary,
            'students' => $studentReports,
            'subject_codes' => $subjectCodes,
            'passed' => $summary['issues'] === 0 && $summary['warnings'] === 0,
        ];
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $student
     * @param array<string, mixed> $graceCondo
     * @return array<int, array<string, mixed>>
     */
    private function validateStudent(array $config, array $student, array $graceCondo): array
    {
        $subjects = (array) ($student['subjects'] ?? []);
        $computedResult = $this->computedResult($subjects);
        $revaluationCount = count(array_filter(
            $subjects,
            static fn (array $subject): bool => (bool) ($subject['revaluation'] ?? false)
        ));
        $checks = [
            $this->validateMarkTotal($student, $graceCondo),
            $this->check(
                $computedResult === ($student['result'] ?? null),
                'result',
                'FF or ABS subjects should agree with the overall result.',
                'Calculated ' . $computedResult . '; printed ' . ($student['result'] ?? 'missing')
            ),
            $this->check(
                !($config['require_revaluation_marker'] ?? false) || $revaluationCount > 0,
                'revaluation-marker',
                'Each revaluation student record should contain at least one # subject.',
                'Found ' . $revaluationCount . ' revaluation-marked subject(s).'
            ),
            $this->check(
                $graceCondo['grace_subject_count'] <= $graceCondo['grace_max_subjects'],
                'grace-count',
                'Grace may appear in at most three subjects per student.',
                'Found ' . $graceCondo['grace_subject_count'] . ' grace-marked subject(s).'
            ),
            $this->check(
                $graceCondo['condonation_subject_count'] <= $graceCondo['condonation_max_subjects'],
                'condonation-count',
                'Condonation may appear at most once per student.',
                'Found ' . $graceCondo['condonation_subject_count'] . ' condonation-marked subject(s).'
            ),
        ];

        foreach ($subjects as $subject) {
            $checks[] = $this->validateSubject($subject);
        }

        return $checks;
    }

    /**
     * @param array<string, mixed> $student
     * @param array<string, mixed> $graceCondo
     * @return array<string, mixed>
     */
    private function validateMarkTotal(array $student, array $graceCondo): array
    {
        $printed = $student['mark_obtained'] ?? null;
        if (!is_numeric($printed)) {
            return $this->check(false, 'marks', 'Mark Obt. should be numeric.', 'Printed mark is missing.');
        }

        $difference = (int) $printed - (int) $graceCondo['base_total'];
        $passed = $difference >= 0
            && $difference <= $graceCondo['max_allowed_adjustment']
            && $graceCondo['grace_subject_count'] <= $graceCondo['grace_max_subjects']
            && $graceCondo['condonation_subject_count'] <= $graceCondo['condonation_max_subjects'];

        return $this->check(
            $passed,
            'marks',
            'Mark Obt. should equal component marks plus valid grace/condonation marks.',
            'Components ' . $graceCondo['base_total']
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
        $baseTotal = array_sum(array_map(
            static fn (array $subject): int => (int) ($subject['total'] ?? 0),
            $subjects
        ));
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

        $graceCapacity = $graceSubjects !== [] ? (int) $config['grace_max_total_marks'] : 0;
        $condonationCapacity = $condonationSubjects !== [] ? (int) $config['condonation_max_marks'] : 0;
        $inferredCondonation = $condonationSubjects !== []
            ? min($condonationCapacity, max(0, $difference - min($difference, $graceCapacity)))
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
            'condonation_capacity' => $condonationCapacity,
            'inferred_condonation_marks' => $inferredCondonation,
            'max_allowed_adjustment' => $graceCapacity + $condonationCapacity,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $subjects
     */
    private function computedResult(array $subjects): string
    {
        foreach ($subjects as $subject) {
            if (($subject['grade'] ?? null) === 'FF' || ($subject['absent'] ?? false)) {
                return 'Fail';
            }
        }

        return 'Pass';
    }

    /**
     * @param array<string, mixed> $subject
     * @return array<string, mixed>
     */
    private function validateSubject(array $subject): array
    {
        $hasMarks = is_int($subject['component_1'] ?? null);
        $knownGrade = ($subject['grade'] ?? null) === null || ($subject['grade'] ?? null) === 'FF';

        return $this->check(
            $hasMarks && $knownGrade,
            'subject',
            'Each subject should contain marks and may contain only FF or ABS status.',
            ($subject['raw'] ?? '') . ' parsed as total ' . ($subject['total'] ?? 'missing')
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function check(bool $passed, string $code, string $message, string $detail, string $severity = 'error'): array
    {
        return compact('passed', 'code', 'message', 'detail', 'severity');
    }

    /**
     * @param array<string, mixed> $studentReport
     */
    private static function studentReportRank(array $studentReport): int
    {
        foreach ((array) ($studentReport['checks'] ?? []) as $check) {
            if (!($check['passed'] ?? false) && ($check['severity'] ?? 'error') === 'error') {
                return 0;
            }
        }

        foreach ((array) ($studentReport['checks'] ?? []) as $check) {
            if (!($check['passed'] ?? false)) {
                return 1;
            }
        }

        return 2;
    }

    /**
     * @param array<string, mixed> $student
     */
    private function studentLabel(array $student): string
    {
        return ($student['roll_number'] ?? '') . ' - ' . ($student['applicant_name'] ?? '');
    }
}
