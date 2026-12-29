# TR Validator

TR Validator checks examination Tabulation Register (TR) PDFs student by student. It compares printed marks and results with calculated values, flags discrepancies, and produces a downloadable text audit log for each PDF. Upload multiple registers to review their results in separate tabs.

## Run locally

Use PHP 8.1 or newer with Fileinfo and sessions enabled, and Composer. The app expects text-selectable PDFs in the supported TR layouts, not scanned images.

1. Clone this repository and run `composer install` in the project directory.
2. Create `storage/passkey.md` locally. Put a unique, case-sensitive passkey on the first line, prefixed with `PASSKEY: `. There is no default passkey. Login fails if the file is missing or empty.
3. Make sure PHP can read the passkey and write to `storage/`. Run `composer serve` and open [localhost:8080](http://localhost:8080/).
4. Sign in, select the register type, and upload the PDF. Stop the local server with Ctrl+C.

For Apache, set the document root to `public/` only. Do not serve the project root or expose `storage/`. The built-in server is intended for local use. The application uses a shared passkey, not individual user accounts.

## Workflows

| Register | Page | Checks |
| --- | --- | --- |
| Final | `index.php` | Component marks, grades, credits, earned grade points (EGP), SGPA and results |
| Provisional | `provisional.php` | Marks, printed totals, grace, condonation, failure and absence markers, and results |
| Revaluation | `revaluation.php` | Provisional checks plus subjects selected for revaluation (`#`) |
| Backlog | `backlog.php` | Attempted subjects (`#`), marks and results, with credit calculations across all printed subjects |

The Subject Credit Database page (`credits.php`) supports searching, editing, and importing credit records. Backlog validation looks first at the PDF's final page, then the local credit database, and prompts for any remaining credits.

## Validation rules

Review [config/rules.php](config/rules.php) before using the app for a different academic scheme.

- Grace (`*`): at most three marks combined across up to three subjects per student.
- Condonation (`**`): at most seven marks in one subject per student.
- An absence (`ABS`) is distinct from a numeric zero. A failed subject (`FF`) earns no credit.
- EGP uses the grade points and subject credits. SGPA divides EGP by the total credits printed in the page header.

The application accepts up to 20 MB per PDF. Check PHP's `upload_max_filesize`, `post_max_size` and `max_file_uploads` when uploading multiple files. Composer installs the PDF parser. Poppler's `pdftotext` is a fallback, and Ghostscript can help recover provisional totals from the page layout.

## Local data

Normal validation stores PDFs in `storage/uploads/` and audit logs in `storage/reports/`. **Clear Storage** removes these files, not the passkey or `storage/subject_credit_database.csv`. Keep the storage directory private. Do not include real registers, audit logs, credentials, or identifiable student data in commits or issue reports.
