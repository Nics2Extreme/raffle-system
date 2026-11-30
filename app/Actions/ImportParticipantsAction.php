<?php

namespace App\Actions;

use App\Enums\ParticipantSource;
use App\Models\Participant;
use App\Support\EmployeeNumber;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\IOFactory;

class ImportParticipantsAction
{
    /**
     * @return array{imported: int, updated: int, skipped: int}
     */
    public function handle(UploadedFile $file): array
    {
        $rows = $this->readRows($file);

        if ($rows === []) {
            throw new InvalidArgumentException('The participant file is empty.');
        }

        $header = array_shift($rows);

        if (! is_array($header)) {
            throw new InvalidArgumentException('The participant file is empty.');
        }

        $columns = $this->mapColumns($header);
        $imported = 0;
        $updated = 0;
        $skipped = 0;

        DB::transaction(function () use ($rows, $columns, &$imported, &$updated, &$skipped): void {
            foreach ($rows as $row) {
                if (! is_array($row) || $this->rowIsBlank($row)) {
                    continue;
                }

                $fullName = trim((string) ($row[$columns['full_name']] ?? ''));
                $employeeNumber = EmployeeNumber::tryNormalize(
                    $this->cellToString($row[$columns['employee_number']] ?? null),
                );

                if ($fullName === '' || $employeeNumber === null) {
                    $skipped++;

                    continue;
                }

                $privacyAgreed = true;

                if ($columns['privacy'] !== null) {
                    $parsed = $this->parsePrivacyConsent(
                        $this->cellToString($row[$columns['privacy']] ?? null),
                    );
                    if ($parsed !== null) {
                        $privacyAgreed = $parsed;
                    }
                }

                $businessUnit = $columns['business_unit'] !== null
                    ? $this->nullableTrim($row[$columns['business_unit']] ?? null)
                    : null;
                $account = $columns['account'] !== null
                    ? $this->nullableTrim($row[$columns['account']] ?? null)
                    : null;

                $participant = Participant::query()->firstOrNew([
                    'employee_number' => $employeeNumber,
                ]);

                $wasExisting = $participant->exists;

                $participant->fill([
                    'full_name' => $fullName,
                    'business_unit' => $businessUnit,
                    'account' => $account,
                    'privacy_agreed' => $privacyAgreed,
                    'source' => ParticipantSource::Import,
                ]);
                $participant->save();

                if ($wasExisting) {
                    $updated++;
                } else {
                    $imported++;
                }
            }
        });

        return [
            'imported' => $imported,
            'updated' => $updated,
            'skipped' => $skipped,
        ];
    }

    /**
     * @return list<array<int, mixed>>
     */
    private function readRows(UploadedFile $file): array
    {
        $extension = strtolower($file->getClientOriginalExtension());

        if (in_array($extension, ['csv', 'txt'], true)) {
            return $this->readCsvRows($file);
        }

        try {
            $spreadsheet = IOFactory::load($file->getRealPath());
        } catch (\Throwable $exception) {
            throw new InvalidArgumentException('Unable to read the uploaded participant file.', 0, $exception);
        }

        /** @var list<array<int, mixed>> $rows */
        $rows = $spreadsheet->getActiveSheet()->toArray(null, true, true, false);

        return $rows;
    }

    /**
     * @return list<array<int, mixed>>
     */
    private function readCsvRows(UploadedFile $file): array
    {
        $handle = fopen($file->getRealPath(), 'r');

        if ($handle === false) {
            throw new InvalidArgumentException('Unable to read the uploaded CSV file.');
        }

        $rows = [];

        while (($row = fgetcsv($handle)) !== false) {
            $rows[] = $row;
        }

        fclose($handle);

        return $rows;
    }

    /**
     * @param  array<int, mixed>  $header
     * @return array{
     *     full_name: int,
     *     employee_number: int,
     *     business_unit: int|null,
     *     account: int|null,
     *     privacy: int|null
     * }
     */
    private function mapColumns(array $header): array
    {
        $normalized = array_map(
            fn (mixed $column): string => strtolower(trim((string) $column)),
            $header,
        );

        $fullName = $this->findColumnIndex($normalized, [
            'ee name',
            'employee name',
            'full name',
            'fullname',
            'name',
        ]);
        $employeeNumber = $this->findColumnIndex($normalized, [
            'ee number',
            'ee no',
            'ee no.',
            'employee number',
            'employee no.',
            'employee no',
            'emp no',
            'emp no.',
            'id number',
        ]);
        $businessUnit = $this->findColumnIndex($normalized, [
            'bu',
            'business unit',
            'business_unit',
        ]);
        $account = $this->findColumnIndex($normalized, [
            'account',
            'acct',
            'account name',
        ]);
        $privacy = $this->findColumnIndex($normalized, [
            'privacy notice',
            'privacy',
            'privacy consent',
        ]);

        if ($fullName === null || $employeeNumber === null) {
            throw new InvalidArgumentException(
                'File must include EE Name and EE Number columns (or Full Name / ID Number).',
            );
        }

        return [
            'full_name' => $fullName,
            'employee_number' => $employeeNumber,
            'business_unit' => $businessUnit,
            'account' => $account,
            'privacy' => $privacy,
        ];
    }

    /**
     * @param  array<int, string>  $normalized
     * @param  array<int, string>  $aliases
     */
    private function findColumnIndex(array $normalized, array $aliases): ?int
    {
        foreach ($aliases as $alias) {
            $index = array_search($alias, $normalized, true);

            if ($index !== false) {
                return (int) $index;
            }
        }

        return null;
    }

    /**
     * @param  array<int, mixed>  $row
     */
    private function rowIsBlank(array $row): bool
    {
        foreach ($row as $value) {
            if (trim((string) $value) !== '') {
                return false;
            }
        }

        return true;
    }

    private function cellToString(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_float($value) || is_int($value)) {
            if (is_float($value) && floor($value) === $value) {
                return (string) (int) $value;
            }

            return (string) $value;
        }

        return trim((string) $value);
    }

    private function nullableTrim(mixed $value): ?string
    {
        $trimmed = trim($this->cellToString($value));

        return $trimmed === '' ? null : $trimmed;
    }

    private function parsePrivacyConsent(string $value): ?bool
    {
        $normalized = strtolower(trim($value));

        return match (true) {
            in_array($normalized, ['agree', 'agreed', 'yes', 'y', 'true', '1'], true) => true,
            in_array($normalized, ['disagree', 'disagreed', 'no', 'n', 'false', '0'], true) => false,
            default => null,
        };
    }
}
