<?php

declare(strict_types=1);

session_start();

use PdfValidator\AuditLogBuilder;
use PdfValidator\AccessGuard;
use PdfValidator\BacklogTrParser;
use PdfValidator\BacklogTrValidator;
use PdfValidator\PdfTextExtractor;
use PdfValidator\SubjectCreditStore;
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
$creditEntry = null;
$creditEntries = [];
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
            $deleted = clearBacklogStorageFiles([$root . '/storage/uploads', $root . '/storage/reports']);
            unset($_SESSION['backlog_pending_batch']);
            unset($_SESSION['backlog_pending']);
            $notice = $deleted . ' stored file(s) cleared.';
        } elseif (($_POST['action'] ?? '') === 'complete_missing_credits') {
            $pending = $_SESSION['backlog_pending_batch'] ?? ($_SESSION['backlog_pending'] ?? null);
            if (!is_array($pending) || !hash_equals((string) ($pending['token'] ?? ''), (string) ($_POST['token'] ?? ''))) {
                throw new ValidationException('The pending Backlog TR credit-entry session expired. Please upload the PDF again.');
            }

            $resultTabs = (array) ($pending['completed_tabs'] ?? []);
            $creditStore = new SubjectCreditStore($root . '/storage/subject_credit_database.csv');
            foreach ((array) ($pending['items'] ?? [$pending]) as $itemIndex => $item) {
                $manualCredits = backlogManualCredits((array) ($item['missing_subjects'] ?? []), (array) ($_POST['credits'][$itemIndex] ?? $_POST['credits'] ?? []));
                $parsed = (array) ($item['parsed'] ?? []);
                $parsed['subject_credits'] = array_merge((array) ($parsed['subject_credits'] ?? []), $manualCredits);
                ksort($parsed['subject_credits']);

                $creditStore->saveManualCredits(
                    $manualCredits,
                    (array) ($parsed['subject_names'] ?? []),
                    basename((string) ($item['pdf_path'] ?? 'manual-entry'))
                );

                [$report, $downloadName] = backlogBuildReport(
                    $root,
                    $config,
                    (string) ($item['pdf_path'] ?? ''),
                    $parsed,
                    $manualCredits,
                    (array) ($item['database_subject_credits'] ?? []),
                    (array) ($item['saved_subject_credits'] ?? [])
                );
                $resultTabs[] = ['report' => $report, 'download_name' => $downloadName, 'file_name' => basename((string) ($item['pdf_path'] ?? 'Backlog TR')), 'error' => null];
            }

            unset($_SESSION['backlog_pending_batch']);
            unset($_SESSION['backlog_pending']);
        } else {
            $uploader = new UploadedPdf((int) $config['max_upload_bytes'], $root . '/storage/uploads');
            $pendingItems = [];
            foreach ($uploader->storeMany($_FILES['pdf'] ?? []) as $pdfPath) {
                $processed = backlogPrepareUpload($root, $config, $pdfPath);
                if ($processed['pending'] !== null) {
                    $pendingItems[] = $processed['pending'];
                    continue;
                }
                $resultTabs[] = $processed['tab'];
            }

            if ($pendingItems !== []) {
                $token = bin2hex(random_bytes(16));
                $_SESSION['backlog_pending_batch'] = [
                    'token' => $token,
                    'completed_tabs' => $resultTabs,
                    'items' => $pendingItems,
                ];
                foreach ($pendingItems as $itemIndex => $item) {
                    $creditEntries[] = [
                        'index' => $itemIndex,
                        'token' => $token,
                        'file_name' => basename((string) $item['pdf_path']),
                        'missing_subjects' => (array) $item['missing_subjects'],
                        'extracted_count' => count((array) ($item['parsed']['subject_credits'] ?? [])),
                    ];
                }
            }
        }
    } catch (Throwable $exception) {
        $error = $exception->getMessage();
    }
}

/**
 * @param array<string, mixed> $config
 * @return array{tab: array<string, mixed>, pending: array<string, mixed>|null}
 */
function backlogPrepareUpload(string $root, array $config, string $pdfPath): array
{
    try {
        $text = (new PdfTextExtractor())->extract($pdfPath);

        if ($text === '') {
            throw new ValidationException('No text was extracted. If this is a scanned PDF, run OCR first.');
        }

        (new TrTypeDetector())->assertType($text, TrTypeDetector::BACKLOG);

        $parsed = (new BacklogTrParser())->parse($text);
        if ($parsed['students'] === []) {
            throw new ValidationException('No student records were found in the Backlog TR text.');
        }

        $creditStore = new SubjectCreditStore($root . '/storage/subject_credit_database.csv');
        $creditMerge = $creditStore->mergePdfCredits(
            (array) ($parsed['subject_credits'] ?? []),
            (array) ($parsed['subject_names'] ?? []),
            basename($pdfPath)
        );
        $parsed['subject_credits'] = $creditMerge['credits'];

        $missingSubjects = backlogMissingCreditSubjects($parsed);
        $databaseCredits = $creditStore->creditsForSubjects($missingSubjects);
        if ($databaseCredits !== []) {
            $parsed['subject_credits'] = array_merge((array) ($parsed['subject_credits'] ?? []), $databaseCredits);
            ksort($parsed['subject_credits']);
        }

        $missingSubjects = backlogMissingCreditSubjects($parsed);
        if ($missingSubjects !== []) {
            return [
                'tab' => ['report' => null, 'download_name' => null, 'file_name' => basename($pdfPath), 'error' => null],
                'pending' => [
                    'pdf_path' => $pdfPath,
                    'parsed' => $parsed,
                    'missing_subjects' => $missingSubjects,
                    'database_subject_credits' => array_merge($creditMerge['stored'], $databaseCredits),
                    'saved_subject_credits' => $creditMerge['saved'],
                ],
            ];
        }

        [$report, $downloadName] = backlogBuildReport(
            $root,
            $config,
            $pdfPath,
            $parsed,
            [],
            array_merge($creditMerge['stored'], $databaseCredits),
            $creditMerge['saved']
        );

        return [
            'tab' => ['report' => $report, 'download_name' => $downloadName, 'file_name' => basename($pdfPath), 'error' => null],
            'pending' => null,
        ];
    } catch (Throwable $exception) {
        return [
            'tab' => ['report' => null, 'download_name' => null, 'file_name' => basename($pdfPath), 'error' => $exception->getMessage()],
            'pending' => null,
        ];
    }
}

function backlogE(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function backlogUrl(string $path = ''): string
{
    $scriptName = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/backlog.php'));
    $basePath = rtrim(str_replace('\\', '/', dirname($scriptName)), '/');

    if ($basePath === '.' || $basePath === '/') {
        $basePath = '';
    }

    return $basePath . '/' . ltrim($path, '/');
}

function backlogNumberText(mixed $value, int $decimals = 2): string
{
    return is_numeric($value) ? number_format((float) $value, $decimals) : 'Missing';
}

/**
 * @param array<string, mixed> $studentReport
 */
function backlogCheckPassed(array $studentReport, string $code): bool
{
    foreach ((array) ($studentReport['checks'] ?? []) as $check) {
        if (($check['code'] ?? '') === $code) {
            return (bool) ($check['passed'] ?? false);
        }
    }

    return false;
}

/**
 * @param array<string, mixed> $parsed
 * @return array<string, string>
 */
function backlogMissingCreditSubjects(array $parsed): array
{
    $subjectCredits = (array) ($parsed['subject_credits'] ?? []);
    $subjectNames = (array) ($parsed['subject_names'] ?? []);
    $missing = [];

    foreach ((array) ($parsed['students'] ?? []) as $student) {
        foreach ((array) ($student['subjects'] ?? []) as $subject) {
            $code = (string) ($subject['code'] ?? '');
            if ($code !== '' && !array_key_exists($code, $subjectCredits)) {
                $missing[$code] = (string) ($subjectNames[$code] ?? $code);
            }
        }
    }

    ksort($missing);

    return $missing;
}

/**
 * @param array<string, string> $missingSubjects
 * @param array<string, mixed> $submitted
 * @return array<string, float>
 */
function backlogManualCredits(array $missingSubjects, array $submitted): array
{
    $credits = [];

    foreach ($missingSubjects as $code => $_name) {
        $value = trim((string) ($submitted[$code] ?? ''));
        if ($value === '' || !is_numeric($value) || (float) $value < 0) {
            throw new ValidationException('Enter a valid credit value for ' . $code . '.');
        }

        $credits[$code] = (float) $value;
    }

    ksort($credits);

    return $credits;
}

/**
 * @param array<string, mixed> $config
 * @param array<string, mixed> $parsed
 * @param array<string, float> $manualCredits
 * @return array{0: array<string, mixed>, 1: string}
 */
function backlogBuildReport(
    string $root,
    array $config,
    string $pdfPath,
    array $parsed,
    array $manualCredits,
    array $databaseCredits = [],
    array $savedCredits = []
): array
{
    $report = (new BacklogTrValidator())->validate(
        $config['backlog_tr'],
        (array) ($parsed['students'] ?? []),
        (array) ($parsed['subject_credits'] ?? [])
    );
    $report['file_name'] = basename($pdfPath);
    $report['skipped_lines'] = (array) ($parsed['skipped_lines'] ?? []);
    $report['manual_subject_credits'] = $manualCredits;
    $report['database_subject_credits'] = $databaseCredits;
    $report['saved_subject_credits'] = $savedCredits;

    $auditText = (new AuditLogBuilder())->build($report);
    $downloadName = pathinfo($pdfPath, PATHINFO_FILENAME) . '.txt';
    $reportDirectory = $root . '/storage/reports';
    if (!is_dir($reportDirectory)) {
        mkdir($reportDirectory, 0775, true);
    }

    file_put_contents($reportDirectory . '/' . $downloadName, $auditText);

    return [$report, $downloadName];
}

/**
 * @param array<int, string> $directories
 */
function clearBacklogStorageFiles(array $directories): int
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
    <title>Backlog TR Validator</title>
    <link rel="icon" type="image/png" href="<?= backlogE(backlogUrl('assets/favicon.png')) ?>">
    <link rel="stylesheet" href="<?= backlogE(backlogUrl('assets/styles.css')) ?>">
</head>
<body>
    <main class="app-shell">
        <header class="site-header">
            <a href="<?= backlogE(backlogUrl('index.php')) ?>" aria-label="TR Validator homepage">
                <img src="<?= backlogE(backlogUrl('assets/logo-engineering.png')) ?>" alt="P.R. Pote Patil College of Engineering and Management logo">
            </a>
            <div>
                <a class="site-title-link" href="<?= backlogE(backlogUrl('index.php')) ?>">
                    <strong>P.R. Pote Patil College of Engineering and Management</strong>
                    <span>Backlog Tabulation Register Validator</span>
                </a>
            </div>
        </header>

        <nav class="mode-nav" aria-label="TR type">
            <a href="<?= backlogE(backlogUrl('index.php')) ?>">Final TR</a>
            <a href="<?= backlogE(backlogUrl('provisional.php')) ?>">Provisional TR</a>
            <a href="<?= backlogE(backlogUrl('revaluation.php')) ?>">Revaluation TR</a>
            <a class="active" href="<?= backlogE(backlogUrl('backlog.php')) ?>">Backlog TR</a>
        </nav>

        <section class="panel intro">
            <div>
                <p class="eyebrow">Backlog Tabulation Register validation</p>
                <p class="lede">Validates marks, grades, # backlog markers, ABS, credits from the final page, EGP, SGPA, grace, condonation, and result status.</p>
                <p class="format-note"><code># identifies subjects attempted in the backlog examination.</code></p>
            </div>
        </section>

        <section class="panel upload-panel">
            <form method="post" enctype="multipart/form-data">
                <label for="pdf">Backlog TR PDF file</label>
                <div class="upload-row">
                    <input id="pdf" name="pdf[]" type="file" accept="application/pdf,.pdf" multiple required>
                    <button type="submit">Validate Backlog TR</button>
                </div>
                <p class="hint">Maximum size: <?= backlogE((int) ($config['max_upload_bytes'] / 1024 / 1024)) ?> MB</p>
            </form>
        </section>

        <?php if ($error !== null): ?>
            <section class="notice error"><?= backlogE($error) ?></section>
        <?php endif; ?>

        <?php if ($notice !== null): ?>
            <section class="notice success"><?= backlogE($notice) ?></section>
        <?php endif; ?>

        <?php if ($creditEntries !== []): ?>
            <section class="panel missing-credit-panel">
                <div class="credit-entry-header">
                    <div>
                        <p class="eyebrow"><?= backlogE(count($creditEntries)) ?> file(s) need credits</p>
                        <h2>Enter missing subject credits</h2>
                        <p class="hint">Add the missing credits below to complete EC, EGP, and SGPA validation for all uploaded backlog files.</p>
                    </div>
                    <a class="download-button secondary" href="<?= backlogE(backlogUrl('backlog.php')) ?>">Clear</a>
                </div>
                <form method="post">
                    <input type="hidden" name="action" value="complete_missing_credits">
                    <input type="hidden" name="token" value="<?= backlogE($creditEntries[0]['token']) ?>">
                    <?php foreach ($creditEntries as $entry): ?>
                        <section class="missing-credit-file">
                            <h2><?= backlogE($entry['file_name']) ?></h2>
                            <p class="hint">The PDF/database provided <?= backlogE($entry['extracted_count']) ?> credit entr<?= $entry['extracted_count'] === 1 ? 'y' : 'ies' ?> for this file.</p>
                            <div class="missing-credit-grid">
                                <?php foreach ($entry['missing_subjects'] as $code => $name): ?>
                                    <label class="credit-input-row">
                                        <span>
                                            <strong><?= backlogE($code) ?></strong>
                                            <small><?= backlogE($name !== '' ? $name : 'Subject name not found in PDF text') ?></small>
                                        </span>
                                        <input name="credits[<?= backlogE($entry['index']) ?>][<?= backlogE($code) ?>]" type="number" min="0" max="20" step="0.5" required>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </section>
                        <?php endforeach; ?>
                    <div class="credit-entry-actions">
                        <button type="submit">Validate With Entered Credits</button>
                    </div>
                </form>
            </section>
        <?php endif; ?>

        <?php if ($resultTabs !== []): ?>
            <div class="result-tabs" role="tablist" aria-label="Uploaded TR results">
                <?php foreach ($resultTabs as $tabIndex => $tab): ?>
                    <div class="result-tab <?= $tabIndex === 0 ? 'active' : '' ?>" data-tab-wrapper>
                        <button class="result-tab-button <?= $tabIndex === 0 ? 'active' : '' ?>" type="button" data-tab-target="backlog-tab-<?= backlogE($tabIndex) ?>"><?= backlogE($tab['file_name']) ?></button>
                        <button class="result-tab-close" type="button" data-tab-close="backlog-tab-<?= backlogE($tabIndex) ?>" aria-label="Close <?= backlogE($tab['file_name']) ?>">x</button>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php foreach ($resultTabs as $tabIndex => $tab): ?>
            <section id="backlog-tab-<?= backlogE($tabIndex) ?>" class="result-tab-panel <?= $tabIndex === 0 ? 'active' : '' ?>">
            <?php if ($tab['error'] !== null): ?>
                <section class="notice error"><?= backlogE($tab['error']) ?></section>
            <?php endif; ?>
            <?php $report = $tab['report']; $downloadName = $tab['download_name']; ?>
            <?php if ($report !== null): ?>
            <?php $summary = $report['summary']; ?>
            <section class="panel result-header">
                <div>
                    <h2><?= $report['passed'] ? 'Backlog TR validation completed' : 'Backlog TR validation found issues' ?></h2>
                </div>
                <div class="report-actions">
                    <a class="download-button secondary" href="<?= backlogE(backlogUrl('backlog.php')) ?>">Clear</a>
                    <a class="download-button" href="<?= backlogE(backlogUrl('backlog.php')) ?>?download=<?= backlogE(rawurlencode($downloadName)) ?>">Download Audit Log</a>
                </div>
            </section>

            <section class="summary-grid">
                <article class="metric"><span>Students</span><strong><?= backlogE($summary['students']) ?></strong></article>
                <article class="metric"><span>Printed Pass</span><strong><?= backlogE($summary['passed_students']) ?></strong></article>
                <article class="metric"><span>Printed Fail</span><strong><?= backlogE($summary['failed_students']) ?></strong></article>
                <article class="metric <?= $summary['issues'] > 0 ? 'bad' : 'good' ?>"><span>Errors</span><strong><?= backlogE($summary['issues']) ?></strong></article>
                <article class="metric warn"><span>Warnings</span><strong><?= backlogE($summary['warnings']) ?></strong></article>
                <article class="metric"><span># Subjects</span><strong><?= backlogE($summary['backlog_subject_count']) ?></strong></article>
            </section>

            <?php if ($report['skipped_lines'] !== []): ?>
                <section class="notice warning"><?= backlogE(count($report['skipped_lines'])) ?> subject line group(s) could not be attached to a student record.</section>
            <?php endif; ?>

            <section class="panel credit-map">
                <h2>Subject Credits</h2>
                <?php if (($report['manual_subject_credits'] ?? []) !== []): ?>
                    <p class="hint">Includes <?= backlogE(count($report['manual_subject_credits'])) ?> user-entered credit value(s) for subjects missing from the PDF final-page credit data.</p>
                <?php endif; ?>
                <?php if (($report['database_subject_credits'] ?? []) !== []): ?>
                    <p class="hint">Includes <?= backlogE(count($report['database_subject_credits'])) ?> credit value(s) loaded from the saved CSV database.</p>
                <?php endif; ?>
                <div class="credit-list">
                    <?php foreach ($report['subject_credits'] as $code => $credit): ?>
                        <?php
                        $sourceLabel = '';
                        if (array_key_exists($code, (array) ($report['manual_subject_credits'] ?? []))) {
                            $sourceLabel = ' manual';
                        } elseif (array_key_exists($code, (array) ($report['database_subject_credits'] ?? []))) {
                            $sourceLabel = ' database';
                        } elseif (array_key_exists($code, (array) ($report['saved_subject_credits'] ?? []))) {
                            $sourceLabel = ' saved';
                        }
                        ?>
                        <span><strong><?= backlogE($code) ?></strong> <?= backlogE(backlogNumberText($credit, 2)) ?><?= backlogE($sourceLabel) ?></span>
                    <?php endforeach; ?>
                </div>
            </section>

            <section class="student-list">
                <?php foreach ($report['students'] as $studentReport): ?>
                    <?php
                    $student = $studentReport['student'];
                    $failedChecks = array_values(array_filter($studentReport['checks'], static fn (array $check): bool => !$check['passed']));
                    $marksVerified = backlogCheckPassed($studentReport, 'marks');
                    $sgpaVerified = backlogCheckPassed($studentReport, 'credit-coverage') && backlogCheckPassed($studentReport, 'sgpa');
                    ?>
                    <article class="panel student-card">
                        <header class="student-header">
                            <div>
                                <h2><?= backlogE($student['roll_number']) ?> - <?= backlogE($student['applicant_name']) ?></h2>
                                <p><?= backlogE($student['mother_name']) ?> / <?= backlogE($student['enrollment_number']) ?> / <?= backlogE($student['gender']) ?></p>
                            </div>
                            <span class="status <?= $studentReport['passed'] ? 'pass' : 'fail' ?>"><?= $studentReport['passed'] ? 'Clear' : count($failedChecks) . ' issue(s)' ?></span>
                        </header>

                        <div class="student-metrics">
                            <span class="<?= $marksVerified ? 'verified' : '' ?>">Marks <strong><?= backlogE($student['mark_obtained']) ?></strong><?= $marksVerified ? '<span class="metric-check" title="Marks verified" aria-label="Marks verified">✓</span>' : '' ?></span>
                            <span>Result <strong><?= backlogE($student['result']) ?></strong></span>
                            <span>Total Credits <strong><?= backlogE(backlogNumberText($student['total_credits'], 0)) ?></strong></span>
                            <span>EC <strong><?= backlogE(backlogNumberText($student['earned_credits'], 0)) ?></strong></span>
                            <span>EGP <strong><?= backlogE(backlogNumberText($student['egp'])) ?></strong></span>
                            <span class="<?= $sgpaVerified ? 'verified' : '' ?>">SGPA <strong><?= backlogE(backlogNumberText($student['sgpa'])) ?></strong><?= $sgpaVerified ? '<span class="metric-check" title="SGPA verified" aria-label="SGPA verified">✓</span>' : '' ?></span>
                            <span>CGPA <strong><?= backlogE(backlogNumberText($student['cgpa'])) ?></strong></span>
                        </div>

                        <?php if ($failedChecks !== []): ?>
                            <div class="rule-list">
                                <?php foreach ($failedChecks as $check): ?>
                                    <article class="rule-item <?= backlogE($check['severity']) ?>">
                                        <span class="dot <?= $check['severity'] === 'warning' ? 'warn' : 'fail' ?>"></span>
                                        <div>
                                            <strong><?= backlogE($check['message']) ?></strong>
                                            <small><?= backlogE($check['detail']) ?></small>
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
                                            <td><?= $subject['backlog'] ? '#' : '' ?><?= backlogE($subject['code']) ?></td>
                                            <td><?= backlogE($subject['component_1']) ?><?= backlogE($subject['component_1_marker']) ?></td>
                                            <td><?= backlogE($subject['component_2']) ?><?= backlogE($subject['component_2_marker']) ?></td>
                                            <td><?= backlogE($subject['total']) ?></td>
                                            <td><?= backlogE(backlogNumberText($report['subject_credits'][$subject['code']] ?? null, 2)) ?></td>
                                            <td><?= backlogE($subject['grade']) ?><?= $subject['absent'] ? ' / ABS' : '' ?></td>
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
            <a href="<?= backlogE(backlogUrl('credits.php')) ?>">Subject Credit Database</a>
            <span aria-hidden="true"> | </span>
            <a href="<?= backlogE(backlogUrl('login.php')) ?>?action=logout">Logout</a>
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
