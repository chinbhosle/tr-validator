<?php

declare(strict_types=1);

namespace PdfValidator;

final class SubjectCreditStore
{
    private const HEADER = ['code', 'name', 'credit', 'source', 'updated_at'];

    public function __construct(private readonly string $path)
    {
    }

    /**
     * @param array<string, float> $pdfCredits
     * @param array<string, string> $subjectNames
     * @return array{credits: array<string, float>, stored: array<string, float>, saved: array<string, float>}
     */
    public function mergePdfCredits(array $pdfCredits, array $subjectNames, string $source): array
    {
        $rows = $this->load();
        $merged = $pdfCredits;
        $stored = [];
        $saved = [];
        $changed = false;

        foreach ($pdfCredits as $code => $credit) {
            $name = $this->normaliseName((string) ($subjectNames[$code] ?? ''));
            if ($name === '') {
                continue;
            }

            $key = $this->key((string) $code, $name);
            if (isset($rows[$key])) {
                $merged[$code] = (float) $rows[$key]['credit'];
                $stored[$code] = (float) $rows[$key]['credit'];
                continue;
            }

            $rows[$key] = $this->row((string) $code, $name, (float) $credit, $source);
            $saved[$code] = (float) $credit;
            $changed = true;
        }

        if ($changed) {
            $this->save($rows);
        }

        ksort($merged);
        ksort($stored);
        ksort($saved);

        return ['credits' => $merged, 'stored' => $stored, 'saved' => $saved];
    }

    /**
     * @param array<string, string> $subjects
     * @return array<string, float>
     */
    public function creditsForSubjects(array $subjects): array
    {
        $rows = $this->load();
        $credits = [];

        foreach ($subjects as $code => $name) {
            $name = $this->normaliseName($name);
            if ($name === '') {
                $name = (string) $code;
            }

            $key = $this->key((string) $code, $name);
            if (isset($rows[$key])) {
                $credits[$code] = (float) $rows[$key]['credit'];
                continue;
            }

            $codeMatches = array_values(array_filter($rows, static fn (array $row): bool => strcasecmp((string) $row['code'], (string) $code) === 0));
            if (count($codeMatches) === 1) {
                $credits[$code] = (float) $codeMatches[0]['credit'];
            }
        }

        ksort($credits);

        return $credits;
    }

    /**
     * @param array<string, float> $credits
     * @param array<string, string> $subjectNames
     */
    public function saveManualCredits(array $credits, array $subjectNames, string $source): void
    {
        $rows = $this->load();
        $changed = false;

        foreach ($credits as $code => $credit) {
            $name = $this->normaliseName((string) ($subjectNames[$code] ?? ''));
            if ($name === '') {
                $name = (string) $code;
            }

            $key = $this->key((string) $code, $name);
            if (isset($rows[$key])) {
                continue;
            }

            $rows[$key] = $this->row((string) $code, $name, (float) $credit, $source);
            $changed = true;
        }

        if ($changed) {
            $this->save($rows);
        }
    }

    /**
     * @return array<int, array<string, string|float>>
     */
    public function all(): array
    {
        return array_values($this->load());
    }

    public function find(string $code, string $name): ?array
    {
        $rows = $this->load();
        $key = $this->key($code, $name);

        return $rows[$key] ?? null;
    }

    public function update(string $originalCode, string $originalName, string $code, string $name, float $credit, string $source): void
    {
        $rows = $this->load();
        $originalKey = $this->key($originalCode, $originalName);
        if (!isset($rows[$originalKey])) {
            throw new ValidationException('Subject credit database row was not found.');
        }

        $code = strtoupper(trim($code));
        $name = $this->normaliseName($name);
        $source = $this->normaliseName($source);
        if ($code === '' || $name === '' || $credit < 0) {
            throw new ValidationException('Enter valid subject code, name, and credit values.');
        }

        $newKey = $this->key($code, $name);
        if ($newKey !== $originalKey && isset($rows[$newKey])) {
            throw new ValidationException('Another row already exists for this exact subject code and name.');
        }

        unset($rows[$originalKey]);
        $rows[$newKey] = $this->row($code, $name, $credit, $source !== '' ? $source : 'manual-correction');

        $this->save($rows);
    }

    /**
     * @return array<string, array<string, string|float>>
     */
    private function load(): array
    {
        if (!is_file($this->path)) {
            return [];
        }

        $handle = fopen($this->path, 'r');
        if ($handle === false) {
            return [];
        }

        $header = fgetcsv($handle);
        $rows = [];

        while (($row = fgetcsv($handle)) !== false) {
            $data = array_combine(self::HEADER, array_pad($row, count(self::HEADER), ''));
            if ($data === false) {
                continue;
            }

            $code = trim((string) $data['code']);
            $name = $this->normaliseName((string) $data['name']);
            if ($code === '' || $name === '' || !is_numeric($data['credit'])) {
                continue;
            }

            $rows[$this->key($code, $name)] = $this->row(
                $code,
                $name,
                (float) $data['credit'],
                (string) $data['source'],
                (string) $data['updated_at']
            );
        }

        fclose($handle);

        return $rows;
    }

    /**
     * @param array<string, array<string, string|float>> $rows
     */
    private function save(array $rows): void
    {
        $directory = dirname($this->path);
        if (!is_dir($directory)) {
            mkdir($directory, 0775, true);
        }

        uasort($rows, static function (array $left, array $right): int {
            return strcmp((string) $left['code'], (string) $right['code'])
                ?: strcmp((string) $left['name'], (string) $right['name']);
        });

        $handle = fopen($this->path, 'w');
        if ($handle === false) {
            throw new ValidationException('Unable to write subject credit database.');
        }

        fputcsv($handle, self::HEADER);
        foreach ($rows as $row) {
            fputcsv($handle, [
                $row['code'],
                $row['name'],
                $row['credit'],
                $row['source'],
                $row['updated_at'],
            ]);
        }

        fclose($handle);
    }

    /**
     * @return array<string, string|float>
     */
    private function row(string $code, string $name, float $credit, string $source, ?string $updatedAt = null): array
    {
        return [
            'code' => $code,
            'name' => $name,
            'credit' => $credit,
            'source' => $source,
            'updated_at' => $updatedAt ?? date('Y-m-d H:i:s'),
        ];
    }

    private function key(string $code, string $name): string
    {
        return strtoupper(trim($code)) . '|' . strtolower($this->normaliseName($name));
    }

    private function normaliseName(string $name): string
    {
        return trim(preg_replace('/\s+/', ' ', $name) ?? '');
    }
}
