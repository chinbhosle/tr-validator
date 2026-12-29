<?php

declare(strict_types=1);

namespace PdfValidator;

final class UploadedPdf
{
    public function __construct(
        private readonly int $maxBytes,
        private readonly string $uploadDirectory
    ) {
    }

    /**
     * @param array<string, mixed> $file
     */
    public function store(array $file): string
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new ValidationException('Upload failed. Please choose a PDF file and try again.');
        }

        if (($file['size'] ?? 0) <= 0 || $file['size'] > $this->maxBytes) {
            throw new ValidationException('The PDF is empty or larger than the allowed size.');
        }

        $tmpName = (string) ($file['tmp_name'] ?? '');
        if ($tmpName === '' || !is_uploaded_file($tmpName)) {
            throw new ValidationException('The upload could not be verified.');
        }

        $mimeType = mime_content_type($tmpName) ?: '';
        $originalName = (string) ($file['name'] ?? 'document.pdf');
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        if ($extension !== 'pdf' || !in_array($mimeType, ['application/pdf', 'application/x-pdf'], true)) {
            throw new ValidationException('Only PDF files are allowed.');
        }

        if (!is_dir($this->uploadDirectory) && !mkdir($this->uploadDirectory, 0775, true)) {
            throw new ValidationException('Upload storage is not writable.');
        }

        $target = rtrim($this->uploadDirectory, DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR
            . $this->safePdfName($originalName);

        if (!move_uploaded_file($tmpName, $target)) {
            throw new ValidationException('The PDF could not be saved.');
        }

        return $target;
    }

    /**
     * @param array<string, mixed> $files
     * @return array<int, string>
     */
    public function storeMany(array $files): array
    {
        $stored = [];
        foreach ($this->normaliseFiles($files) as $file) {
            $stored[] = $this->store($file);
        }

        return $stored;
    }

    private function safePdfName(string $originalName): string
    {
        $baseName = pathinfo($originalName, PATHINFO_FILENAME);
        $baseName = preg_replace('/[<>:"\/\\\\|?*\x00-\x1F]/', '', $baseName) ?? 'document';
        $baseName = trim(preg_replace('/\s+/', ' ', $baseName) ?? $baseName);

        if ($baseName === '') {
            $baseName = 'document';
        }

        $name = $baseName . '.pdf';
        $target = rtrim($this->uploadDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $name;
        if (!is_file($target)) {
            return $name;
        }

        return $baseName . '-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.pdf';
    }

    /**
     * @param array<string, mixed> $files
     * @return array<int, array<string, mixed>>
     */
    private function normaliseFiles(array $files): array
    {
        if (!is_array($files['name'] ?? null)) {
            return $files === [] ? [] : [$files];
        }

        $normalised = [];
        foreach ((array) $files['name'] as $index => $name) {
            if (($files['error'][$index] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                continue;
            }

            $normalised[] = [
                'name' => $name,
                'type' => $files['type'][$index] ?? '',
                'tmp_name' => $files['tmp_name'][$index] ?? '',
                'error' => $files['error'][$index] ?? UPLOAD_ERR_NO_FILE,
                'size' => $files['size'][$index] ?? 0,
            ];
        }

        return $normalised;
    }
}
