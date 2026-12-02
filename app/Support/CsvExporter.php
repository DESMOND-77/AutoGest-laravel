<?php

namespace App\Support;

use Symfony\Component\HttpFoundation\StreamedResponse;

class CsvExporter
{
    /**
     * @param  array<int, string>  $header
     * @param  iterable<array<int, string|int|float>>  $rows
     */
    public static function stream(string $filename, array $header, iterable $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($header, $rows) {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, $header);

            foreach ($rows as $row) {
                // CSV quoting does not stop spreadsheet formula evaluation.
                $safeRow = array_map(static function ($value) {
                    if (is_string($value) && preg_match('/^[\s\x00-\x1f]*[=+@\-\t\r]/u', $value)) {
                        return "'".$value;
                    }

                    return $value;
                }, $row);
                fputcsv($handle, $safeRow);
            }

            fclose($handle);
        }, $filename);
    }
}
