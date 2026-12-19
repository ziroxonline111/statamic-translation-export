<?php

namespace KareliaLabs\TranslationExport\Formats;

use KareliaLabs\TranslationExport\ImportException;

/**
 * CSV with one row per segment: unit, entry, field, source, target, job.
 * Every cell is quoted, as RFC 4180 allows (a quote inside a cell is doubled,
 * backslashes are plain text), the file starts with a UTF-8 byte order mark for
 * spreadsheet apps, and source and target use the same inline markup as the
 * XLIFF files.
 *
 * A cell that a spreadsheet app would run as a formula (one starting with =, +,
 * -, @, a tab or a carriage return), or that starts with an apostrophe, gets an
 * apostrophe in front. The import takes it off again.
 */
final class Csv
{
    public const COLUMNS = ['unit', 'entry', 'field', 'source', 'target', 'job'];

    public static function write(array $file): string
    {
        $lines = [self::line(self::COLUMNS)];

        foreach ($file['entries'] as $entry) {
            foreach ($entry['units'] as $unit) {
                $lines[] = self::line([
                    $unit['id'],
                    self::guard($entry['title']),
                    self::guard($unit['label']),
                    self::guard(Markup::toString($unit['source'], $unit['codes'])),
                    $unit['target'] === null ? '' : self::guard(Markup::toString($unit['target'], $unit['codes'])),
                    $file['stamp'],
                ]);
            }
        }

        return "\xEF\xBB\xBF".implode("\r\n", $lines)."\r\n";
    }

    /**
     * One row with every cell in quotes. A reader that keeps track of quotes
     * across the row never splits a cell at a semicolon or tab inside it. A
     * reader that honours quotes only at the start of a cell, as RFC 4180 and
     * PHP's str_getcsv do, can still split such a cell if it uses semicolons or
     * tabs as separators: open the file with commas as separators.
     */
    private static function line(array $cells): string
    {
        return implode(',', array_map(fn ($cell) => '"'.str_replace('"', '""', (string) $cell).'"', $cells));
    }

    public static function guard(string $value): string
    {
        return $value !== '' && str_contains("=+-@\t\r'", $value[0]) ? "'".$value : $value;
    }

    public static function unguard(string $value): string
    {
        return strlen($value) > 1 && $value[0] === "'" && str_contains("=+-@\t\r'", $value[1]) ? substr($value, 1) : $value;
    }

    /**
     * @return array{stamp: ?string, language: null, units: array<string, array>, duplicates: string[]}
     */
    public static function read(string $contents, int $maxUnits): array
    {
        $contents = self::utf8($contents);
        $delimiter = self::delimiter($contents);

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $contents);
        rewind($handle);

        $header = array_map(fn ($cell) => strtolower(trim((string) $cell)), fgetcsv($handle, null, $delimiter, '"', '') ?: []);
        $columns = array_flip($header);

        foreach (['unit', 'target', 'job'] as $required) {
            if (! isset($columns[$required])) {
                fclose($handle);

                throw new ImportException(__('This CSV file has no ":column" column. Import the file as it was exported, with its first row.', ['column' => $required]));
            }
        }

        $units = [];
        $duplicates = [];
        $stamp = null;
        $rows = 0;

        while (($row = fgetcsv($handle, null, $delimiter, '"', '')) !== false) {
            if ($row === [null] || $row === ['']) {
                continue;
            }

            if (++$rows > $maxUnits) {
                fclose($handle);

                throw new ImportException(__('The file has more than the :max segments allowed in one import.', ['max' => $maxUnits]));
            }

            $id = trim((string) ($row[$columns['unit']] ?? ''));
            $job = trim((string) ($row[$columns['job']] ?? ''));

            if ($id === '') {
                continue;
            }

            if ($stamp !== null && $job !== $stamp) {
                fclose($handle);

                throw new ImportException(__('The rows of this file come from different exports. Import each exported file on its own.'));
            }

            $stamp = $job;

            if (array_key_exists($id, $units)) {
                $duplicates[] = $id;

                continue;
            }

            $target = self::unguard((string) ($row[$columns['target']] ?? ''));
            $units[$id] = $target === '' ? [] : Markup::fromString($target, $tags);

            if ($target !== '') {
                Markup::limit($id, $tags);
            }
        }

        fclose($handle);

        return ['stamp' => $stamp, 'language' => null, 'units' => $units, 'duplicates' => $duplicates];
    }

    /** Spreadsheet apps in many countries save with semicolons or tabs. */
    private static function delimiter(string $contents): string
    {
        $line = strtok($contents, "\n") ?: '';

        foreach ([',', ';', "\t"] as $delimiter) {
            $cells = array_map(fn ($cell) => strtolower(trim((string) $cell)), str_getcsv($line, $delimiter, '"', ''));

            if (in_array('unit', $cells, true) && in_array('target', $cells, true)) {
                return $delimiter;
            }
        }

        return ',';
    }

    private static function utf8(string $contents): string
    {
        if (str_starts_with($contents, "\xEF\xBB\xBF")) {
            return substr($contents, 3);
        }

        if (str_starts_with($contents, "\xFF\xFE") || str_starts_with($contents, "\xFE\xFF")) {
            return mb_convert_encoding(substr($contents, 2), 'UTF-8', str_starts_with($contents, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE');
        }

        if (! mb_check_encoding($contents, 'UTF-8')) {
            throw new ImportException(__('The file is not UTF-8 text. Save it from your spreadsheet app as "CSV UTF-8".'));
        }

        return $contents;
    }
}
