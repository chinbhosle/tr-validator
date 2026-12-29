<?php

declare(strict_types=1);

namespace PdfValidator;

final class ProvisionalAuditLogBuilder
{
    /**
     * @param array<string, mixed> $report
     */
    public function build(array $report): string
    {
        $summary = (array) ($report['summary'] ?? []);
        $lines = [
            (string) ($report['audit_title'] ?? 'PROVISIONAL TR VALIDATION AUDIT LOG'),
            'Generated: ' . date('Y-m-d H:i:s'),
            '',
            'SUMMARY',
            'Students parsed: ' . ($summary['students'] ?? 0),
            'Printed pass count: ' . ($summary['passed_students'] ?? 0),
            'Printed fail count: ' . ($summary['failed_students'] ?? 0),
            'Errors: ' . ($summary['issues'] ?? 0),
            'Warnings: ' . ($summary['warnings'] ?? 0),
            'Unique subject codes: ' . ($summary['subject_count'] ?? 0),
            'Revaluation-marked subjects: ' . ($summary['revaluation_subject_count'] ?? 0),
            'Maximum condonation marks found: ' . ($summary['max_condonation_marks'] ?? 0)
                . (($summary['max_condonation_student'] ?? '') !== '' ? ' (' . $summary['max_condonation_student'] . ')' : ''),
            'Maximum grace subject count: ' . ($summary['max_grace_subject_count'] ?? 0)
                . (($summary['max_grace_student'] ?? '') !== '' ? ' (' . $summary['max_grace_student'] . ')' : ''),
            '',
            'GRACE/CONDO VALIDATIONS',
        ];

        foreach ((array) ($report['students'] ?? []) as $studentReport) {
            $student = (array) ($studentReport['student'] ?? []);
            $graceCondo = (array) ($studentReport['grace_condonation'] ?? []);

            if (($graceCondo['adjustment'] ?? 0) <= 0 && ($graceCondo['grace_subject_count'] ?? 0) <= 0 && ($graceCondo['condonation_subject_count'] ?? 0) <= 0) {
                continue;
            }

            $lines[] = ($student['roll_number'] ?? 'Unknown roll') . ' | '
                . ($student['applicant_name'] ?? 'Unknown student')
                . ' | adjustment ' . ($graceCondo['adjustment'] ?? 0)
                . ' | grace subjects ' . (implode(',', (array) ($graceCondo['grace_subjects'] ?? [])) ?: 'none')
                . ' | condonation subjects ' . (implode(',', (array) ($graceCondo['condonation_subjects'] ?? [])) ?: 'none')
                . ' | allowed adjustment ' . ($graceCondo['max_allowed_adjustment'] ?? 0);
        }

        $lines[] = '';
        $lines[] = 'DETAILS';

        foreach ((array) ($report['students'] ?? []) as $studentReport) {
            $student = (array) ($studentReport['student'] ?? []);
            $failedChecks = array_values(array_filter(
                (array) ($studentReport['checks'] ?? []),
                static fn (array $check): bool => !($check['passed'] ?? false)
            ));

            if ($failedChecks === []) {
                continue;
            }

            $lines[] = '';
            $lines[] = ($student['roll_number'] ?? 'Unknown roll') . ' | '
                . ($student['applicant_name'] ?? 'Unknown student') . ' | '
                . ($student['result'] ?? 'Unknown result');

            foreach ($failedChecks as $check) {
                $lines[] = strtoupper((string) ($check['severity'] ?? 'error'))
                    . ' [' . ($check['code'] ?? 'check') . '] '
                    . ($check['message'] ?? '') . ' '
                    . ($check['detail'] ?? '');
            }
        }

        return implode(PHP_EOL, $lines) . PHP_EOL;
    }
}
