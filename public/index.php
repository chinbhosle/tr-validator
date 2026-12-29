<?php

declare(strict_types=1);

use PdfValidator\AuditLogBuilder;
use PdfValidator\AccessGuard;
use PdfValidator\PdfTextExtractor;
use PdfValidator\SubjectCreditStore;
use PdfValidator\TrParser;
use PdfValidator\TrTypeDetector;
use PdfValidator\TrValidator;
use PdfValidator\UploadedPdf;
use PdfValidator\ValidationException;

$root = dirname(__DIR__);
$autoload = $root . '/vendor/autoload.php';

if (is_file($autoload)) {
    require $autoload;
} else {
    spl_autoload_register(static function (string $class): void {
        $prefix = 'PdfValidator\\';
        if (!str_starts_with($class, $prefix)) {
            return;
        }

        $path = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($path)) {
            require $path;
        }
    });
}

(new AccessGuard())->requireAuthenticated($root);

$config = require $root . '/config/rules.php';
$error = null;
$notice = null;
$report = null;
$downloadName = null;
$resultTabs = [];

if (isset($_GET['download'])) {
    $file = basename((string) $_GET['download']);
    $path = $root . '/storage/reports/' . $file;

    if (preg_match('/^[^\/\\\\]+\.txt$/', $file) === 1 && is_file($path)) {
        header('Content-Type: text/plain; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $file . '"');
        readfile($path);
        exit;
    }

    http_response_code(404);
    echo 'Audit log not found.';
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (($_POST['action'] ?? '') === 'clear_storage') {
            $deleted = clearStorageFiles([
                $root . '/storage/uploads',
                $root . '/storage/reports',
            ]);
            $notice = $deleted . ' stored file(s) cleared.';
            throw new RuntimeException('__storage_cleared__');
        }

        $uploader = new UploadedPdf(
            (int) $config['max_upload_bytes'],
            $root . '/storage/uploads'
        );

        foreach ($uploader->storeMany($_FILES['pdf'] ?? []) as $pdfPath) {
            $resultTabs[] = processFinalTr($root, $config, $pdfPath);
        }
    } catch (Throwable $exception) {
        if ($exception->getMessage() === '__storage_cleared__') {
            // Stop normal upload processing after the maintenance action.
        } else {
        $error = $exception->getMessage();
        }
    }
}

/**
 * @param array<string, mixed> $config
 * @return array{report: array<string, mixed>|null, download_name: string|null, file_name: string, error: string|null}
 */
function processFinalTr(string $root, array $config, string $pdfPath): array
{
    try {
        $text = (new PdfTextExtractor())->extract($pdfPath);

        if ($text === '') {
            throw new ValidationException('No text was extracted. If this is a scanned PDF, run OCR first.');
        }

        (new TrTypeDetector())->assertType($text, TrTypeDetector::FINAL);

        $parsed = (new TrParser())->parse($text);
        if ($parsed['students'] === []) {
            throw new ValidationException('No student records were found in the TR text.');
        }

        $creditStore = new SubjectCreditStore($root . '/storage/subject_credit_database.csv');
        $creditMerge = $creditStore->mergePdfCredits(
            (array) ($parsed['subject_credits'] ?? []),
            (array) ($parsed['subject_names'] ?? []),
            basename($pdfPath)
        );
        $parsed['subject_credits'] = $creditMerge['credits'];

        $report = (new TrValidator())->validate($config['tr'], $parsed['students'], $parsed['subject_credits']);
        $report['file_name'] = basename($pdfPath);
        $report['skipped_lines'] = $parsed['skipped_lines'];
        $report['database_subject_credits'] = $creditMerge['stored'];
        $report['saved_subject_credits'] = $creditMerge['saved'];

        $auditText = (new AuditLogBuilder())->build($report);
        $downloadName = pathinfo($pdfPath, PATHINFO_FILENAME) . '.txt';
        $reportDirectory = $root . '/storage/reports';
        if (!is_dir($reportDirectory)) {
            mkdir($reportDirectory, 0775, true);
        }

        file_put_contents($reportDirectory . '/' . $downloadName, $auditText);

        return ['report' => $report, 'download_name' => $downloadName, 'file_name' => basename($pdfPath), 'error' => null];
    } catch (Throwable $exception) {
        return ['report' => null, 'download_name' => null, 'file_name' => basename($pdfPath), 'error' => $exception->getMessage()];
    }
}

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function appUrl(string $path = ''): string
{
    $scriptName = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
    $basePath = rtrim(str_replace('\\', '/', dirname($scriptName)), '/');

    if ($basePath === '.' || $basePath === '/') {
        $basePath = '';
    }

    return $basePath . '/' . ltrim($path, '/');
}

function numberText(mixed $value, int $decimals = 2): string
{
    return is_numeric($value) ? number_format((float) $value, $decimals) : 'Missing';
}

/**
 * @param array<string, mixed> $studentReport
 */
function checkPassed(array $studentReport, string $code): bool
{
    foreach ((array) ($studentReport['checks'] ?? []) as $check) {
        if (($check['code'] ?? '') === $code) {
            return (bool) ($check['passed'] ?? false);
        }
    }

    return false;
}

/**
 * @param array<int, string> $directories
 */
function clearStorageFiles(array $directories): int
{
    $deleted = 0;

    foreach ($directories as $directory) {
        if (!is_dir($directory)) {
            continue;
        }

        $files = scandir($directory);
        if ($files === false) {
            continue;
        }

        foreach ($files as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }

            $path = $directory . DIRECTORY_SEPARATOR . $file;
            if (is_file($path) && unlink($path)) {
                $deleted++;
            }
        }
    }

    return $deleted;
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>TR Validator</title>
    <link rel="icon" type="image/png" href="<?= e(appUrl('assets/favicon.png')) ?>">
    <link rel="stylesheet" href="<?= e(appUrl('assets/styles.css')) ?>">
</head>
<body>
    <main class="app-shell">
        <header class="site-header">
            <a href="<?= e(appUrl('index.php')) ?>" aria-label="TR Validator homepage">
                <img src="<?= e(appUrl('assets/logo-engineering.png')) ?>" alt="P.R. Pote Patil College of Engineering and Management logo">
            </a>
            <div>
                <a class="site-title-link" href="<?= e(appUrl('index.php')) ?>">
                <strong>P.R. Pote Patil College of Engineering and Management</strong>
                <span>Final Tabulation Register Validator</span>
                </a>
            </div>
        </header>

        <nav class="mode-nav" aria-label="TR type">
            <a class="active" href="<?= e(appUrl('index.php')) ?>">Final TR</a>
            <a href="<?= e(appUrl('provisional.php')) ?>">Provisional TR</a>
            <a href="<?= e(appUrl('revaluation.php')) ?>">Revaluation TR</a>
            <a href="<?= e(appUrl('backlog.php')) ?>">Backlog TR</a>
        </nav>

        <section class="panel intro">
            <div>
                <p class="eyebrow">Tabulation Register validation</p>
                <p class="lede">Built only for internal use at COE Office. Subject-wise credits are fetched from each uploaded TR PDF.</p>
                <p class="format-note"><code>This tool works only for new TR formats from Summer 2026 onwards.</code></p>
            </div>
        </section>

        <section class="panel upload-panel">
            <form method="post" enctype="multipart/form-data">
                <label for="pdf">TR PDF file</label>
                <div class="upload-row">
                    <input id="pdf" name="pdf[]" type="file" accept="application/pdf,.pdf" multiple required>
                    <button type="submit">Validate TR</button>
                </div>
                <p class="hint">Maximum size: <?= e((int) ($config['max_upload_bytes'] / 1024 / 1024)) ?> MB</p>
            </form>
        </section>

        <?php if ($error !== null): ?>
            <section class="notice error">
                <?= e($error) ?>
            </section>
        <?php endif; ?>

        <?php if ($notice !== null): ?>
            <section class="notice success">
                <?= e($notice) ?>
            </section>
        <?php endif; ?>

        <?php if ($resultTabs !== []): ?>
            <div class="result-tabs" role="tablist" aria-label="Uploaded TR results">
                <?php foreach ($resultTabs as $tabIndex => $tab): ?>
                    <div class="result-tab <?= $tabIndex === 0 ? 'active' : '' ?>" data-tab-wrapper>
                        <button class="result-tab-button <?= $tabIndex === 0 ? 'active' : '' ?>" type="button" data-tab-target="final-tab-<?= e($tabIndex) ?>"><?= e($tab['file_name']) ?></button>
                        <button class="result-tab-close" type="button" data-tab-close="final-tab-<?= e($tabIndex) ?>" aria-label="Close <?= e($tab['file_name']) ?>">x</button>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php foreach ($resultTabs as $tabIndex => $tab): ?>
            <section id="final-tab-<?= e($tabIndex) ?>" class="result-tab-panel <?= $tabIndex === 0 ? 'active' : '' ?>">
            <?php if ($tab['error'] !== null): ?>
                <section class="notice error"><?= e($tab['error']) ?></section>
            <?php endif; ?>
            <?php $report = $tab['report']; $downloadName = $tab['download_name']; ?>
            <?php if ($report !== null): ?>
            <?php $summary = $report['summary']; ?>
            <section class="panel result-header">
                <div>
                    <h2><?= $report['passed'] ? 'TR validation completed' : 'TR validation found issues' ?></h2>
                </div>
                <div class="report-actions">
                    <a class="download-button secondary" href="<?= e(appUrl('index.php')) ?>">Clear</a>
                    <a class="download-button" href="<?= e(appUrl('index.php')) ?>?download=<?= e(rawurlencode($downloadName)) ?>">Download Audit Log</a>
                </div>
            </section>

            <section class="summary-grid">
                <article class="metric">
                    <span>Students</span>
                    <strong><?= e($summary['students']) ?></strong>
                </article>
                <article class="metric">
                    <span>Printed Pass</span>
                    <strong><?= e($summary['passed_students']) ?></strong>
                </article>
                <article class="metric">
                    <span>Printed Fail</span>
                    <strong><?= e($summary['failed_students']) ?></strong>
                </article>
                <article class="metric <?= $summary['issues'] > 0 ? 'bad' : 'good' ?>">
                    <span>Errors</span>
                    <strong><?= e($summary['issues']) ?></strong>
                </article>
                <article class="metric warn">
                    <span>Warnings</span>
                    <strong><?= e($summary['warnings']) ?></strong>
                </article>
                <article class="metric">
                    <span>Total Subjects</span>
                    <strong><?= e($summary['subject_credits']) ?></strong>
                </article>
            </section>

            <section class="panel grace-summary">
                <h2>Grace/Condo Summary</h2>
                <p>Maximum condonation marks found: <strong><?= e($summary['max_condonation_marks']) ?></strong><?= $summary['max_condonation_student'] !== '' ? ' / ' . e($summary['max_condonation_student']) : '' ?></p>
                <p>Student having maximum count of <code>*</code>: <strong><?= e($summary['max_grace_subject_count']) ?></strong><?= $summary['max_grace_student'] !== '' ? ' / ' . e($summary['max_grace_student']) : '' ?></p>
            </section>

            <?php if ($report['skipped_lines'] !== []): ?>
                <section class="notice warning">
                    <?= e(count($report['skipped_lines'])) ?> subject line group(s) could not be attached to a student record.
                </section>
            <?php endif; ?>

            <section class="panel credit-map">
                <h2>PDF Subject Credits</h2>
                <?php if (($report['database_subject_credits'] ?? []) !== []): ?>
                    <p class="hint">Includes <?= e(count($report['database_subject_credits'])) ?> credit value(s) loaded from the saved CSV database for matching subject code-name combinations.</p>
                <?php endif; ?>
                <div class="credit-list">
                    <?php foreach ($report['subject_credits'] as $code => $credit): ?>
                        <?php
                        $sourceLabel = '';
                        if (array_key_exists($code, (array) ($report['database_subject_credits'] ?? []))) {
                            $sourceLabel = ' database';
                        } elseif (array_key_exists($code, (array) ($report['saved_subject_credits'] ?? []))) {
                            $sourceLabel = ' saved';
                        }
                        ?>
                        <span><strong><?= e($code) ?></strong> <?= e(numberText($credit, 2)) ?><?= e($sourceLabel) ?></span>
                    <?php endforeach; ?>
                </div>
            </section>

            <section class="student-list">
                <?php foreach ($report['students'] as $studentReport): ?>
                    <?php
                    $student = $studentReport['student'];
                    $failedChecks = array_values(array_filter(
                        $studentReport['checks'],
                        static fn (array $check): bool => !$check['passed']
                    ));
                    $marksVerified = checkPassed($studentReport, 'marks');
                    $sgpaVerified = checkPassed($studentReport, 'sgpa');
                    ?>
                    <article class="panel student-card">
                        <header class="student-header">
                            <div>
                                <h2><?= e($student['roll_number']) ?> - <?= e($student['applicant_name']) ?></h2>
                                <p><?= e($student['mother_name']) ?> / <?= e($student['enrollment_number']) ?> / <?= e($student['gender']) ?></p>
                            </div>
                            <span class="status <?= $studentReport['passed'] ? 'pass' : 'fail' ?>">
                                <?= $studentReport['passed'] ? 'Clear' : count($failedChecks) . ' issue(s)' ?>
                            </span>
                        </header>

                        <div class="student-metrics">
                            <span class="<?= $marksVerified ? 'verified' : '' ?>">Marks <strong><?= e($student['mark_obtained']) ?></strong><?= $marksVerified ? '<span class="metric-check" title="Marks verified" aria-label="Marks verified">✓</span>' : '' ?></span>
                            <span>Result <strong><?= e($student['result']) ?></strong></span>
                            <span>Total Credits <strong><?= e(numberText($student['total_credits'], 0)) ?></strong></span>
                            <span>EC <strong><?= e(numberText($student['earned_credits'], 0)) ?></strong></span>
                            <span>EGP <strong><?= e(numberText($student['egp'])) ?></strong></span>
                            <span class="<?= $sgpaVerified ? 'verified' : '' ?>">SGPA <strong><?= e(numberText($student['sgpa'])) ?></strong><?= $sgpaVerified ? '<span class="metric-check" title="SGPA verified" aria-label="SGPA verified">✓</span>' : '' ?></span>
                            <span>CGPA <strong><?= e(numberText($student['cgpa'])) ?></strong></span>
                        </div>

                        <?php $graceCondo = $studentReport['grace_condonation']; ?>
                        <?php if ($graceCondo['adjustment'] > 0 || $graceCondo['grace_subject_count'] > 0 || $graceCondo['condonation_subject_count'] > 0): ?>
                            <div class="grace-line">
                                Grace/Condo: adjustment <?= e($graceCondo['adjustment']) ?>,
                                grace subjects <?= e(implode(', ', $graceCondo['grace_subjects']) ?: 'none') ?>,
                                condonation subjects <?= e(implode(', ', $graceCondo['condonation_subjects']) ?: 'none') ?>
                            </div>
                        <?php endif; ?>

                        <?php if ($failedChecks !== []): ?>
                            <div class="rule-list">
                                <?php foreach ($failedChecks as $check): ?>
                                    <article class="rule-item <?= e($check['severity']) ?>">
                                        <span class="dot <?= $check['severity'] === 'warning' ? 'warn' : 'fail' ?>"></span>
                                        <div>
                                            <strong><?= e($check['message']) ?></strong>
                                            <small><?= e($check['detail']) ?></small>
                                        </div>
                                    </article>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>

                        <details>
                            <summary>Subject details</summary>
                            <table>
                                <thead>
                                    <tr>
                                        <th>Subject</th>
                                        <th>Component 1</th>
                                        <th>Component 2</th>
                                        <th>Total</th>
                                        <th>Credit</th>
                                        <th>Grade</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($student['subjects'] as $subject): ?>
                                        <tr>
                                            <td><?= e($subject['code']) ?></td>
                                            <td><?= e($subject['component_1']) ?><?= e($subject['component_1_marker']) ?></td>
                                            <td><?= e($subject['component_2']) ?><?= e($subject['component_2_marker']) ?></td>
                                            <td><?= e($subject['total']) ?></td>
                                            <td><?= e(numberText($report['subject_credits'][$subject['code']] ?? null, 2)) ?></td>
                                            <td><?= e($subject['grade']) ?><?= $subject['absent'] ? ' / ABS' : '' ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </details>
                    </article>
                <?php endforeach; ?>
            </section>
            <?php endif; ?>
            </section>
        <?php endforeach; ?>

        <footer class="app-footer">
            <a href="<?= e(appUrl('credits.php')) ?>">Subject Credit Database</a>
            <span aria-hidden="true"> | </span>
            <a href="<?= e(appUrl('login.php')) ?>?action=logout">Logout</a>
        </footer>

        <form class="clear-storage-form" method="post" onsubmit="return confirm('Clear all uploaded PDFs and audit logs?');">
            <input type="hidden" name="action" value="clear_storage">
            <button type="submit">Clear Storage</button>
        </form>
    </main>
    <script>
        const activateResultTab = (button) => {
            document.querySelectorAll('[data-tab-wrapper]').forEach((item) => item.classList.remove('active'));
            document.querySelectorAll('.result-tab-button').forEach((item) => item.classList.remove('active'));
            document.querySelectorAll('.result-tab-panel').forEach((item) => item.classList.remove('active'));
            button.closest('[data-tab-wrapper]')?.classList.add('active');
            button.classList.add('active');
            document.getElementById(button.dataset.tabTarget)?.classList.add('active');
        };

        document.querySelectorAll('.result-tab-button').forEach((button) => {
            button.addEventListener('click', () => activateResultTab(button));
        });

        document.querySelectorAll('.result-tab-close').forEach((button) => {
            button.addEventListener('click', () => {
                const panel = document.getElementById(button.dataset.tabClose);
                const wrapper = button.closest('[data-tab-wrapper]');
                const wasActive = panel?.classList.contains('active') || wrapper?.classList.contains('active');
                const nextWrapper = wrapper?.nextElementSibling?.matches('[data-tab-wrapper]') ? wrapper.nextElementSibling : null;
                const previousWrapper = wrapper?.previousElementSibling?.matches('[data-tab-wrapper]') ? wrapper.previousElementSibling : null;

                panel?.remove();
                wrapper?.remove();

                if (wasActive) {
                    const nextButton = (nextWrapper ?? previousWrapper)?.querySelector('.result-tab-button')
                        ?? document.querySelector('.result-tab-button');
                    if (nextButton !== null) {
                        activateResultTab(nextButton);
                    }
                }

                if (document.querySelectorAll('.result-tab-button').length === 0) {
                    document.querySelector('.result-tabs')?.remove();
                }
            });
        });
    </script>
</body>
</html>
