<?php

declare(strict_types=1);

use PdfValidator\AccessGuard;
use PdfValidator\SubjectCreditStore;
use PdfValidator\BacklogTrParser;
use PdfValidator\PdfTextExtractor;
use PdfValidator\TrParser;
use PdfValidator\TrTypeDetector;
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

$store = new SubjectCreditStore($root . '/storage/subject_credit_database.csv');
$config = require $root . '/config/rules.php';
$error = null;
$notice = null;
$importStats = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (($_POST['action'] ?? '') === 'import_credits') {
            $importStats = creditsImportPdfs(
                $_FILES['credit_pdfs'] ?? [],
                $store,
                (int) $config['max_upload_bytes'],
                $root . '/storage/uploads'
            );
            $notice = 'Subject credit import completed.';
        } else {
            $originalCode = (string) ($_POST['original_code'] ?? '');
            $originalName = (string) ($_POST['original_name'] ?? '');
            $code = (string) ($_POST['code'] ?? '');
            $name = (string) ($_POST['name'] ?? '');
            $credit = trim((string) ($_POST['credit'] ?? ''));
            $source = (string) ($_POST['source'] ?? 'manual-correction');

            if ($credit === '' || !is_numeric($credit)) {
                throw new ValidationException('Enter a valid credit value.');
            }

            $store->update($originalCode, $originalName, $code, $name, (float) $credit, $source);
            $notice = 'Subject credit row updated.';
            $_GET['edit'] = null;
        }
    } catch (Throwable $exception) {
        $error = $exception->getMessage();
    }
}

$filters = [
    'q' => trim((string) ($_GET['q'] ?? '')),
    'code' => trim((string) ($_GET['code'] ?? '')),
    'name' => trim((string) ($_GET['name'] ?? '')),
    'source' => trim((string) ($_GET['source'] ?? '')),
];

$allRows = $store->all();
$suggestions = [
    'q' => [],
    'code' => [],
    'name' => [],
    'source' => [],
];

foreach ($allRows as $row) {
    $code = (string) ($row['code'] ?? '');
    $name = (string) ($row['name'] ?? '');
    $source = (string) ($row['source'] ?? '');

    if ($code !== '') {
        $suggestions['code'][$code] = true;
    }

    if ($name !== '') {
        $suggestions['name'][$name] = true;
    }

    if ($source !== '') {
        $suggestions['source'][$source] = true;
    }

    if ($code !== '' || $name !== '') {
        $suggestions['q'][trim($code . ' - ' . $name)] = true;
    }

    if ($source !== '') {
        $suggestions['q'][$source] = true;
    }
}

foreach ($suggestions as $key => $values) {
    $suggestions[$key] = array_keys($values);
    natcasesort($suggestions[$key]);
    $suggestions[$key] = array_values($suggestions[$key]);
}

$rows = array_values(array_filter($allRows, static function (array $row) use ($filters): bool {
    $haystack = strtolower((string) $row['code'] . ' ' . (string) $row['name'] . ' ' . (string) $row['source']);

    foreach ($filters as $key => $value) {
        if ($value === '') {
            continue;
        }

        if ($key === 'q' && !str_contains($haystack, strtolower($value))) {
            return false;
        }

        if ($key !== 'q' && !str_contains(strtolower((string) ($row[$key] ?? '')), strtolower($value))) {
            return false;
        }
    }

    return true;
}));

$editRow = null;
$editCode = (string) ($_GET['edit_code'] ?? '');
$editName = (string) ($_GET['edit_name'] ?? '');
if ($editCode !== '' && $editName !== '') {
    $editRow = $store->find($editCode, $editName);
}

function creditsE(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function creditsUrl(string $path = ''): string
{
    $scriptName = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/credits.php'));
    $basePath = rtrim(str_replace('\\', '/', dirname($scriptName)), '/');

    if ($basePath === '.' || $basePath === '/') {
        $basePath = '';
    }

    return $basePath . '/' . ltrim($path, '/');
}

/**
 * @param array<string, mixed> $files
 * @return array<string, mixed>
 */
function creditsImportPdfs(array $files, SubjectCreditStore $store, int $maxBytes, string $uploadDirectory): array
{
    $uploads = creditsNormaliseUploads($files);
    if ($uploads === []) {
        throw new ValidationException('Choose at least one TR PDF file to import.');
    }

    if (count($uploads) > 10) {
        throw new ValidationException('Upload a maximum of 10 TR PDF files at a time.');
    }

    $stats = [
        'files' => 0,
        'parsed' => 0,
        'new_entries' => 0,
        'existing_entries' => 0,
        'credit_entries_found' => 0,
        'skipped_without_names' => 0,
        'deleted_temp_files' => 0,
        'rows' => [],
    ];

    foreach ($uploads as $upload) {
        $fileStats = [
            'file' => (string) ($upload['name'] ?? 'document.pdf'),
            'type' => 'Unknown',
            'credits_found' => 0,
            'new_entries' => 0,
            'existing_entries' => 0,
            'skipped_without_names' => 0,
            'status' => 'Skipped',
            'message' => '',
        ];
        $pdfPath = null;

        try {
            $pdfPath = creditsStoreImportPdf($upload, $maxBytes, $uploadDirectory);
            $text = (new PdfTextExtractor())->extract($pdfPath);
            if ($text === '') {
                throw new ValidationException('No text was extracted.');
            }

            $type = (new TrTypeDetector())->detect($text);
            $fileStats['type'] = match ($type) {
                TrTypeDetector::BACKLOG => 'Backlog',
                TrTypeDetector::PROVISIONAL => 'Provisional',
                TrTypeDetector::FINAL => 'Final',
                default => 'Unknown',
            };

            if ($type === TrTypeDetector::PROVISIONAL) {
                $fileStats['status'] = 'Skipped';
                $fileStats['message'] = 'Provisional TR has no subject-credit data.';
            } else {
                $parsed = $type === TrTypeDetector::BACKLOG
                    ? (new BacklogTrParser())->parse($text)
                    : (new TrParser())->parse($text);

                $subjectCredits = (array) ($parsed['subject_credits'] ?? []);
                $subjectNames = (array) ($parsed['subject_names'] ?? []);
                $fileStats['credits_found'] = count($subjectCredits);
                $fileStats['skipped_without_names'] = creditsCountMissingNames($subjectCredits, $subjectNames);

                if ($subjectCredits === []) {
                    $fileStats['status'] = 'Skipped';
                    $fileStats['message'] = 'No subject-credit entries were found.';
                } else {
                    $merge = $store->mergePdfCredits($subjectCredits, $subjectNames, $fileStats['file']);
                    $fileStats['new_entries'] = count($merge['saved']);
                    $fileStats['existing_entries'] = count($merge['stored']);
                    $fileStats['status'] = 'Imported';
                    $fileStats['message'] = 'Credit data processed.';
                    $stats['parsed']++;
                }
            }
        } catch (Throwable $exception) {
            $fileStats['status'] = 'Failed';
            $fileStats['message'] = $exception->getMessage();
        } finally {
            if ($pdfPath !== null && is_file($pdfPath) && unlink($pdfPath)) {
                $stats['deleted_temp_files']++;
            }
        }

        $stats['files']++;
        $stats['credit_entries_found'] += $fileStats['credits_found'];
        $stats['new_entries'] += $fileStats['new_entries'];
        $stats['existing_entries'] += $fileStats['existing_entries'];
        $stats['skipped_without_names'] += $fileStats['skipped_without_names'];
        $stats['rows'][] = $fileStats;
    }

    return $stats;
}

/**
 * @param array<string, mixed> $files
 * @return array<int, array<string, mixed>>
 */
function creditsNormaliseUploads(array $files): array
{
    $names = (array) ($files['name'] ?? []);
    $uploads = [];

    foreach ($names as $index => $name) {
        if (($files['error'][$index] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            continue;
        }

        $uploads[] = [
            'name' => $name,
            'type' => $files['type'][$index] ?? '',
            'tmp_name' => $files['tmp_name'][$index] ?? '',
            'error' => $files['error'][$index] ?? UPLOAD_ERR_NO_FILE,
            'size' => $files['size'][$index] ?? 0,
        ];
    }

    return $uploads;
}

/**
 * @param array<string, mixed> $file
 */
function creditsStoreImportPdf(array $file, int $maxBytes, string $uploadDirectory): string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new ValidationException('Upload failed for this file.');
    }

    if (($file['size'] ?? 0) <= 0 || $file['size'] > $maxBytes) {
        throw new ValidationException('The PDF is empty or larger than the allowed size.');
    }

    $tmpName = (string) ($file['tmp_name'] ?? '');
    if ($tmpName === '' || !is_uploaded_file($tmpName)) {
        throw new ValidationException('The upload could not be verified.');
    }

    $originalName = (string) ($file['name'] ?? 'document.pdf');
    if (strtolower(pathinfo($originalName, PATHINFO_EXTENSION)) !== 'pdf') {
        throw new ValidationException('Only PDF files are allowed.');
    }

    $mimeType = mime_content_type($tmpName) ?: '';
    if (!in_array($mimeType, ['application/pdf', 'application/x-pdf'], true)) {
        throw new ValidationException('Only PDF files are allowed.');
    }

    if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0775, true)) {
        throw new ValidationException('Temporary upload storage is not writable.');
    }

    $safeName = preg_replace('/[<>:"\/\\\\|?*\x00-\x1F]/', '', pathinfo($originalName, PATHINFO_FILENAME)) ?: 'document';
    $target = rtrim($uploadDirectory, DIRECTORY_SEPARATOR)
        . DIRECTORY_SEPARATOR
        . 'credit-import-' . bin2hex(random_bytes(6)) . '-' . trim((string) $safeName) . '.pdf';

    if (!move_uploaded_file($tmpName, $target)) {
        throw new ValidationException('The PDF could not be saved temporarily.');
    }

    return $target;
}

/**
 * @param array<string, float> $subjectCredits
 * @param array<string, string> $subjectNames
 */
function creditsCountMissingNames(array $subjectCredits, array $subjectNames): int
{
    $count = 0;
    foreach ($subjectCredits as $code => $_credit) {
        if (trim((string) ($subjectNames[$code] ?? '')) === '') {
            $count++;
        }
    }

    return $count;
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Subject Credit Database</title>
    <link rel="icon" type="image/png" href="<?= creditsE(creditsUrl('assets/favicon.png')) ?>">
    <link rel="stylesheet" href="<?= creditsE(creditsUrl('assets/styles.css')) ?>?v=<?= creditsE((string) filemtime($root . '/public/assets/styles.css')) ?>">
</head>
<body>
    <main class="app-shell">
        <header class="site-header">
            <a href="<?= creditsE(creditsUrl('index.php')) ?>" aria-label="TR Validator homepage">
                <img src="<?= creditsE(creditsUrl('assets/logo-engineering.png')) ?>" alt="P.R. Pote Patil College of Engineering and Management logo">
            </a>
            <div>
                <a class="site-title-link" href="<?= creditsE(creditsUrl('index.php')) ?>">
                    <strong>P.R. Pote Patil College of Engineering and Management</strong>
                    <span>Subject Credit Database</span>
                </a>
            </div>
        </header>

        <nav class="mode-nav" aria-label="TR type">
            <a href="<?= creditsE(creditsUrl('index.php')) ?>">Final TR</a>
            <a href="<?= creditsE(creditsUrl('provisional.php')) ?>">Provisional TR</a>
            <a href="<?= creditsE(creditsUrl('revaluation.php')) ?>">Revaluation TR</a>
            <a href="<?= creditsE(creditsUrl('backlog.php')) ?>">Backlog TR</a>
            <a class="active" href="<?= creditsE(creditsUrl('credits.php')) ?>">Subject Credits</a>
        </nav>

        <section class="panel intro">
            <p class="eyebrow">CSV database</p>
            <p class="lede">Subject credits are matched by the exact subject code and subject name combination.</p>
        </section>

        <?php if ($error !== null): ?>
            <section class="notice error"><?= creditsE($error) ?></section>
        <?php endif; ?>

        <?php if ($notice !== null): ?>
            <section class="notice success"><?= creditsE($notice) ?></section>
        <?php endif; ?>

        <section class="panel credit-import-panel">
            <h2>Import Credits From TR PDFs</h2>
            <form method="post" enctype="multipart/form-data" class="credit-import-form">
                <input type="hidden" name="action" value="import_credits">
                <label>TR PDF files
                    <input name="credit_pdfs[]" type="file" accept="application/pdf,.pdf" multiple required>
                </label>
                <div class="credit-entry-actions">
                    <button type="submit">Import Credit Data</button>
                </div>
                <p class="hint">Upload up to 10 TR PDFs. Temporary PDFs are deleted immediately after parsing.</p>
            </form>
        </section>

        <?php if ($importStats !== null): ?>
            <section class="panel import-stats-panel">
                <h2>Import Summary</h2>
                <div class="summary-grid import-summary-grid">
                    <article class="metric"><span>Files</span><strong><?= creditsE($importStats['files']) ?></strong></article>
                    <article class="metric"><span>Parsed</span><strong><?= creditsE($importStats['parsed']) ?></strong></article>
                    <article class="metric good"><span>New Rows</span><strong><?= creditsE($importStats['new_entries']) ?></strong></article>
                    <article class="metric"><span>Existing</span><strong><?= creditsE($importStats['existing_entries']) ?></strong></article>
                    <article class="metric warn"><span>No Name</span><strong><?= creditsE($importStats['skipped_without_names']) ?></strong></article>
                    <article class="metric"><span>Deleted PDFs</span><strong><?= creditsE($importStats['deleted_temp_files']) ?></strong></article>
                </div>
                <div class="table-scroll">
                    <table class="credit-import-table">
                        <thead>
                            <tr>
                                <th>File</th>
                                <th>Type</th>
                                <th>Credits Found</th>
                                <th>New</th>
                                <th>Existing</th>
                                <th>No Name</th>
                                <th>Status</th>
                                <th>Message</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ((array) $importStats['rows'] as $row): ?>
                                <tr>
                                    <td><?= creditsE($row['file']) ?></td>
                                    <td><?= creditsE($row['type']) ?></td>
                                    <td><?= creditsE($row['credits_found']) ?></td>
                                    <td><?= creditsE($row['new_entries']) ?></td>
                                    <td><?= creditsE($row['existing_entries']) ?></td>
                                    <td><?= creditsE($row['skipped_without_names']) ?></td>
                                    <td><?= creditsE($row['status']) ?></td>
                                    <td><?= creditsE($row['message']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($editRow !== null): ?>
            <section class="panel credit-edit-panel">
                <h2>Edit Subject Credit</h2>
                <form method="post" class="credit-edit-form">
                    <input type="hidden" name="original_code" value="<?= creditsE($editRow['code']) ?>">
                    <input type="hidden" name="original_name" value="<?= creditsE($editRow['name']) ?>">
                    <label>Code <input name="code" value="<?= creditsE($editRow['code']) ?>" required></label>
                    <label>Name <input name="name" value="<?= creditsE($editRow['name']) ?>" required></label>
                    <label>Credit <input name="credit" type="number" min="0" max="20" step="0.5" value="<?= creditsE($editRow['credit']) ?>" required></label>
                    <label>Source <input name="source" value="<?= creditsE($editRow['source']) ?>"></label>
                    <div class="credit-entry-actions">
                        <a class="download-button secondary" href="<?= creditsE(creditsUrl('credits.php')) ?>">Cancel</a>
                        <button type="submit">Save Correction</button>
                    </div>
                </form>
            </section>
        <?php endif; ?>

        <section class="panel credit-filter-panel">
            <form method="get" class="credit-filter-form">
                <label>Search <input name="q" value="<?= creditsE($filters['q']) ?>" placeholder="Any code, name, source" list="credit-search-suggestions" autocomplete="on"></label>
                <label>Code <input name="code" value="<?= creditsE($filters['code']) ?>" list="credit-code-suggestions" autocomplete="on"></label>
                <label>Name <input name="name" value="<?= creditsE($filters['name']) ?>" list="credit-name-suggestions" autocomplete="on"></label>
                <label>Source <input name="source" value="<?= creditsE($filters['source']) ?>" list="credit-source-suggestions" autocomplete="on"></label>
                <datalist id="credit-search-suggestions">
                    <?php foreach ($suggestions['q'] as $value): ?>
                        <option value="<?= creditsE($value) ?>"></option>
                    <?php endforeach; ?>
                </datalist>
                <datalist id="credit-code-suggestions">
                    <?php foreach ($suggestions['code'] as $value): ?>
                        <option value="<?= creditsE($value) ?>"></option>
                    <?php endforeach; ?>
                </datalist>
                <datalist id="credit-name-suggestions">
                    <?php foreach ($suggestions['name'] as $value): ?>
                        <option value="<?= creditsE($value) ?>"></option>
                    <?php endforeach; ?>
                </datalist>
                <datalist id="credit-source-suggestions">
                    <?php foreach ($suggestions['source'] as $value): ?>
                        <option value="<?= creditsE($value) ?>"></option>
                    <?php endforeach; ?>
                </datalist>
                <div class="credit-entry-actions">
                    <a class="download-button secondary" href="<?= creditsE(creditsUrl('credits.php')) ?>">Clear Filters</a>
                    <button type="submit">Apply Filters</button>
                </div>
            </form>
        </section>

        <section class="panel credit-database-panel">
            <div class="credit-database-header">
                <h2><?= creditsE(count($rows)) ?> row(s)</h2>
                <p class="hint">Database file: <code>storage/subject_credit_database.csv</code></p>
            </div>

            <div class="table-scroll">
                <table class="credit-database-table">
                    <thead>
                        <tr>
                            <th>Code</th>
                            <th>Name</th>
                            <th>Credit</th>
                            <th>Source</th>
                            <th>Updated</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($rows === []): ?>
                            <tr><td colspan="6">No subject credit rows found.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($rows as $row): ?>
                            <tr>
                                <td><strong><?= creditsE($row['code']) ?></strong></td>
                                <td><?= creditsE($row['name']) ?></td>
                                <td><?= creditsE(number_format((float) $row['credit'], 2)) ?></td>
                                <td><?= creditsE($row['source']) ?></td>
                                <td><?= creditsE($row['updated_at']) ?></td>
                                <td>
                                    <a class="table-action" href="<?= creditsE(creditsUrl('credits.php')) ?>?edit_code=<?= creditsE(rawurlencode((string) $row['code'])) ?>&edit_name=<?= creditsE(rawurlencode((string) $row['name'])) ?>">Edit</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <footer class="app-footer">
            <a href="<?= creditsE(creditsUrl('credits.php')) ?>">Subject Credit Database</a>
            <span aria-hidden="true"> | </span>
            <a href="<?= creditsE(creditsUrl('login.php')) ?>?action=logout">Logout</a>
        </footer>
    </main>
</body>
</html>
