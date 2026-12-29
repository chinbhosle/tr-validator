<?php

declare(strict_types=1);

namespace PdfValidator;

final class AuditLogBuilder
{
    /**
     * @param array<string, mixed> $report
     */
    public function build(array $report): string
    {
        $summary = (array) ($report['summary'] ?? []);
        $lines = [
            'TR VALIDATION AUDIT LOG',
            'Generated: ' . date('Y-m-d H:i:s'),
            '',
            'SUMMARY',
            'Students parsed: ' . ($summary['students'] ?? 0),
            'Printed pass count: ' . ($summary['passed_students'] ?? 0),
            'Printed fail count: ' . ($summary['failed_students'] ?? 0),
            'Errors: ' . ($summary['issues'] ?? 0),
            'Warnings: ' . ($summary['warnings'] ?? 0),
            'Subject credit entries available: ' . ($summary['subject_credits'] ?? 0),
            'Maximum condonation marks found: ' . ($summary['max_condonation_marks'] ?? 0)
                . (($summary['max_condonation_student'] ?? '') !== '' ? ' (' . $summary['max_condonation_student'] . ')' : ''),
            'Maximum grace subject count: ' . ($summary['max_grace_subject_count'] ?? 0)
                . (($summary['max_grace_student'] ?? '') !== '' ? ' (' . $summary['max_grace_student'] . ')' : ''),
            '',
            'SUBJECT CREDITS',
        ];

        foreach ((array) ($report['subject_credits'] ?? []) as $code => $credit) {
            $manual = array_key_exists((string) $code, (array) ($report['manual_subject_credits'] ?? []));
            $database = array_key_exists((string) $code, (array) ($report['database_subject_credits'] ?? []));
            $saved = array_key_exists((string) $code, (array) ($report['saved_subject_credits'] ?? []));
            $source = $manual ? 'user-entered' : ($database ? 'database' : ($saved ? 'saved to database' : 'pdf'));
            $lines[] = $code . ': ' . number_format((float) $credit, 2) . ' (' . $source . ')';
        }

        $lines = array_merge($lines, [
            '',
            'GRACE/CONDO VALIDATIONS',
        ]);

        foreach ((array) ($report['students'] ?? []) as $studentReport) {
            $student = (array) ($studentReport['student'] ?? []);
            $graceCondo = (array) ($studentReport['grace_condonation'] ?? []);

            if (($graceCondo['adjustment'] ?? 0) <= 0 && ($graceCondo['grace_subject_count'] ?? 0) <= 0 && ($graceCondo['condonation_subject_count'] ?? 0) <= 0) {
                continue;
            }

            $lines[] = ($student['roll_number'] ?? 'Unknown roll') . ' | '
                . ($student['applicant_name'] ?? 'Unknown student')
                . ' | adjustment ' . ($graceCondo['adjustment'] ?? 0)
                . ' | grace subjects ' . implode(',', (array) ($graceCondo['grace_subjects'] ?? []))
                . ' | condonation subjects ' . implode(',', (array) ($graceCondo['condonation_subjects'] ?? []))
                . ' | allowed adjustment ' . ($graceCondo['max_allowed_adjustment'] ?? 0);
        }

        $lines = array_merge($lines, [
            '',
            'DETAILS',
        ]);

        foreach ((array) ($report['students'] ?? []) as $studentReport) {
            $student = (array) ($studentReport['student'] ?? []);
            $lines[] = '';
            $lines[] = ($student['roll_number'] ?? 'Unknown roll') . ' | '
                . ($student['applicant_name'] ?? 'Unknown student') . ' | '
                . ($student['result'] ?? 'Unknown result');

            foreach ((array) ($studentReport['checks'] ?? []) as $check) {
                if ($check['passed'] ?? false) {
                    continue;
                }

                $lines[] = strtoupper((string) ($check['severity'] ?? 'error'))
                    . ' [' . ($check['code'] ?? 'check') . '] '
                    . ($check['message'] ?? '')
                    . ' '
                    . ($check['detail'] ?? '');
            }
        }

        return implode(PHP_EOL, $lines) . PHP_EOL;
    }
}
