<?php

declare(strict_types=1);

use PdfValidator\AccessGuard;
use PdfValidator\PdfTextExtractor;
use PdfValidator\ProvisionalAuditLogBuilder;
use PdfValidator\ProvisionalTrParser;
use PdfValidator\ProvisionalTrValidator;
use PdfValidator\TrTypeDetector;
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
            $deleted = clearProvisionalStorageFiles([
                $root . '/storage/uploads',
                $root . '/storage/reports',
            ]);
            $notice = $deleted . ' stored file(s) cleared.';
        } else {
            $uploader = new UploadedPdf(
                (int) $config['max_upload_bytes'],
                $root . '/storage/uploads'
            );

            foreach ($uploader->storeMany($_FILES['pdf'] ?? []) as $pdfPath) {
                $resultTabs[] = processProvisionalTr($root, $config, $pdfPath);
            }
        }
    } catch (Throwable $exception) {
        $error = $exception->getMessage();
    }
}

/**
 * @param array<string, mixed> $config
 * @return array{report: array<string, mixed>|null, download_name: string|null, file_name: string, error: string|null}
 */
function processProvisionalTr(string $root, array $config, string $pdfPath): array
{
    try {
        $text = (new PdfTextExtractor())->extractProvisional($pdfPath);

        if ($text === '') {
            throw new ValidationException('No text was extracted. If this is a scanned PDF, run OCR first.');
        }

        (new TrTypeDetector())->assertType($text, TrTypeDetector::PROVISIONAL);

        $parsed = (new ProvisionalTrParser())->parse($text);
        if ($parsed['students'] === []) {
            throw new ValidationException('No student records were found in the Provisional TR text.');
        }

        $validationConfig = $config['provisional_tr'];
        $validationConfig['expected_subjects'] = 0;

        $report = (new ProvisionalTrValidator())->validate(
            $validationConfig,
            $parsed['students'],
            $parsed['subject_codes']
        );
        $report['file_name'] = basename($pdfPath);
        $report['skipped_lines'] = $parsed['skipped_lines'];

        $auditText = (new ProvisionalAuditLogBuilder())->build($report);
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

function provisionalE(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function provisionalUrl(string $path = ''): string
{
    $scriptName = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/provisional.php'));
    $basePath = rtrim(str_replace('\\', '/', dirname($scriptName)), '/');

    if ($basePath === '.' || $basePath === '/') {
        $basePath = '';
    }

    return $basePath . '/' . ltrim($path, '/');
}

/**
 * @param array<string, mixed> $studentReport
 */
function provisionalCheckPassed(array $studentReport, string $code): bool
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
function clearProvisionalStorageFiles(array $directories): int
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
    <title>Provisional TR Validator</title>
    <link rel="icon" type="image/png" href="<?= provisionalE(provisionalUrl('assets/favicon.png')) ?>">
    <link rel="stylesheet" href="<?= provisionalE(provisionalUrl('assets/styles.css')) ?>">
</head>
<body>
    <main class="app-shell">
        <header class="site-header">
            <a href="<?= provisionalE(provisionalUrl('index.php')) ?>" aria-label="TR Validator homepage">
                <img src="<?= provisionalE(provisionalUrl('assets/logo-engineering.png')) ?>" alt="P.R. Pote Patil College of Engineering and Management logo">
            </a>
            <div>
                <a class="site-title-link" href="<?= provisionalE(provisionalUrl('index.php')) ?>">
                    <strong>P.R. Pote Patil College of Engineering and Management</strong>
                    <span>Provisional Tabulation Register Validator</span>
                </a>
            </div>
        </header>

        <nav class="mode-nav" aria-label="TR type">
            <a href="<?= provisionalE(provisionalUrl('index.php')) ?>">Final TR</a>
            <a class="active" href="<?= provisionalE(provisionalUrl('provisional.php')) ?>">Provisional TR</a>
            <a href="<?= provisionalE(provisionalUrl('revaluation.php')) ?>">Revaluation TR</a>
            <a href="<?= provisionalE(provisionalUrl('backlog.php')) ?>">Backlog TR</a>
        </nav>

        <section class="panel intro">
            <div>
                <p class="eyebrow">Provisional Tabulation Register validation</p>
                <p class="lede">Validates subject marks, grand totals, grace, condonation, FF, ABS, and printed result status.</p>
                <p class="format-note"><code>Designed for the marks-only Provisional TR format.</code></p>
            </div>
        </section>

        <section class="panel upload-panel">
            <form method="post" enctype="multipart/form-data">
                <label for="pdf">Provisional TR PDF file</label>
                <div class="upload-row">
                    <input id="pdf" name="pdf[]" type="file" accept="application/pdf,.pdf" multiple required>
                    <button type="submit">Validate Provisional TR</button>
                </div>
                <p class="hint">Maximum size: <?= provisionalE((int) ($config['max_upload_bytes'] / 1024 / 1024)) ?> MB</p>
            </form>
        </section>

        <?php if ($error !== null): ?>
            <section class="notice error"><?= provisionalE($error) ?></section>
        <?php endif; ?>

        <?php if ($notice !== null): ?>
            <section class="notice success"><?= provisionalE($notice) ?></section>
        <?php endif; ?>

        <?php if ($resultTabs !== []): ?>
            <div class="result-tabs" role="tablist" aria-label="Uploaded TR results">
                <?php foreach ($resultTabs as $tabIndex => $tab): ?>
                    <div class="result-tab <?= $tabIndex === 0 ? 'active' : '' ?>" data-tab-wrapper>
                        <button class="result-tab-button <?= $tabIndex === 0 ? 'active' : '' ?>" type="button" data-tab-target="provisional-tab-<?= provisionalE($tabIndex) ?>"><?= provisionalE($tab['file_name']) ?></button>
                        <button class="result-tab-close" type="button" data-tab-close="provisional-tab-<?= provisionalE($tabIndex) ?>" aria-label="Close <?= provisionalE($tab['file_name']) ?>">x</button>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php foreach ($resultTabs as $tabIndex => $tab): ?>
            <section id="provisional-tab-<?= provisionalE($tabIndex) ?>" class="result-tab-panel <?= $tabIndex === 0 ? 'active' : '' ?>">
            <?php if ($tab['error'] !== null): ?>
                <section class="notice error"><?= provisionalE($tab['error']) ?></section>
            <?php endif; ?>
            <?php $report = $tab['report']; $downloadName = $tab['download_name']; ?>
            <?php if ($report !== null): ?>
            <?php $summary = $report['summary']; ?>
            <section class="panel result-header">
                <div>
                    <h2><?= $report['passed'] ? 'Provisional TR validation completed' : 'Provisional TR validation found issues' ?></h2>
                </div>
                <div class="report-actions">
                    <a class="download-button secondary" href="<?= provisionalE(provisionalUrl('provisional.php')) ?>">Clear</a>
                    <a class="download-button" href="<?= provisionalE(provisionalUrl('provisional.php')) ?>?download=<?= provisionalE(rawurlencode($downloadName)) ?>">Download Audit Log</a>
                </div>
            </section>

            <section class="summary-grid">
                <article class="metric"><span>Students</span><strong><?= provisionalE($summary['students']) ?></strong></article>
                <article class="metric"><span>Printed Pass</span><strong><?= provisionalE($summary['passed_students']) ?></strong></article>
                <article class="metric"><span>Printed Fail</span><strong><?= provisionalE($summary['failed_students']) ?></strong></article>
                <article class="metric <?= $summary['issues'] > 0 ? 'bad' : 'good' ?>"><span>Errors</span><strong><?= provisionalE($summary['issues']) ?></strong></article>
                <article class="metric warn"><span>Warnings</span><strong><?= provisionalE($summary['warnings']) ?></strong></article>
                <article class="metric"><span>Subject Codes</span><strong><?= provisionalE($summary['subject_count']) ?></strong></article>
            </section>

            <section class="panel grace-summary">
                <h2>Grace/Condo Summary</h2>
                <p>Maximum condonation marks found: <strong><?= provisionalE($summary['max_condonation_marks']) ?></strong><?= $summary['max_condonation_student'] !== '' ? ' / ' . provisionalE($summary['max_condonation_student']) : '' ?></p>
                <p>Student having maximum count of <code>*</code>: <strong><?= provisionalE($summary['max_grace_subject_count']) ?></strong><?= $summary['max_grace_student'] !== '' ? ' / ' . provisionalE($summary['max_grace_student']) : '' ?></p>
            </section>

            <?php if ($report['skipped_lines'] !== []): ?>
                <section class="notice warning">
                    <?= provisionalE(count($report['skipped_lines'])) ?> subject line group(s) could not be attached to a student record.
                </section>
            <?php endif; ?>

            <section class="panel credit-map">
                <h2>Detected Subject Codes</h2>
                <div class="credit-list">
                    <?php foreach ($report['subject_codes'] as $code): ?>
                        <span><strong><?= provisionalE($code) ?></strong></span>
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
                    $marksVerified = provisionalCheckPassed($studentReport, 'marks');
                    ?>
                    <article class="panel student-card">
                        <header class="student-header">
                            <div>
                                <h2><?= provisionalE($student['roll_number']) ?> - <?= provisionalE($student['applicant_name']) ?></h2>
                                <p><?= provisionalE($student['mother_name']) ?> / <?= provisionalE($student['enrollment_number']) ?> / <?= provisionalE($student['gender']) ?></p>
                            </div>
                            <span class="status <?= $studentReport['passed'] ? 'pass' : 'fail' ?>">
                                <?= $studentReport['passed'] ? 'Clear' : count($failedChecks) . ' issue(s)' ?>
                            </span>
                        </header>

                        <div class="student-metrics provisional-metrics">
                            <span class="<?= $marksVerified ? 'verified' : '' ?>">Marks <strong><?= provisionalE($student['mark_obtained']) ?></strong><?= $marksVerified ? '<span class="metric-check" title="Marks verified" aria-label="Marks verified">✓</span>' : '' ?></span>
                            <span>Result <strong><?= provisionalE($student['result']) ?></strong></span>
                            <span>Subjects <strong><?= provisionalE(count($student['subjects'])) ?></strong></span>
                        </div>

                        <?php $graceCondo = $studentReport['grace_condonation']; ?>
                        <?php if ($graceCondo['adjustment'] > 0 || $graceCondo['grace_subject_count'] > 0 || $graceCondo['condonation_subject_count'] > 0): ?>
                            <div class="grace-line">
                                Grace/Condo: adjustment <?= provisionalE($graceCondo['adjustment']) ?>,
                                grace subjects <?= provisionalE(implode(', ', $graceCondo['grace_subjects']) ?: 'none') ?>,
                                condonation subjects <?= provisionalE(implode(', ', $graceCondo['condonation_subjects']) ?: 'none') ?>
                            </div>
                        <?php endif; ?>

                        <?php if ($failedChecks !== []): ?>
                            <div class="rule-list">
                                <?php foreach ($failedChecks as $check): ?>
                                    <article class="rule-item <?= provisionalE($check['severity']) ?>">
                                        <span class="dot <?= $check['severity'] === 'warning' ? 'warn' : 'fail' ?>"></span>
                                        <div>
                                            <strong><?= provisionalE($check['message']) ?></strong>
                                            <small><?= provisionalE($check['detail']) ?></small>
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
                                        <th>Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($student['subjects'] as $subject): ?>
                                        <tr>
                                            <td><?= provisionalE($subject['code']) ?></td>
                                            <td><?= provisionalE($subject['component_1']) ?><?= provisionalE($subject['component_1_marker']) ?></td>
                                            <td><?= provisionalE($subject['component_2']) ?><?= provisionalE($subject['component_2_marker']) ?></td>
                                            <td><?= provisionalE($subject['total']) ?></td>
                                            <td><?= provisionalE($subject['grade'] ?? '') ?><?= $subject['absent'] ? (($subject['grade'] ?? null) !== null ? ' / ' : '') . 'ABS' : '' ?></td>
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
            <a href="<?= provisionalE(provisionalUrl('credits.php')) ?>">Subject Credit Database</a>
            <span aria-hidden="true"> | </span>
            <a href="<?= provisionalE(provisionalUrl('login.php')) ?>?action=logout">Logout</a>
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
