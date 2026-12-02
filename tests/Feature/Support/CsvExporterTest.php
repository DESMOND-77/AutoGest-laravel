<?php

use App\Support\CsvExporter;

it('neutralizes spreadsheet formulas in exported string cells', function () {
    $response = CsvExporter::stream('test.csv', ['Name', 'Number'], [
        ['=HYPERLINK("https://example.com")', 42],
        [" \t+1+1", -3],
        ['@SUM(A1:A2)', 0],
        ['-cmd', 1],
    ]);
    ob_start();
    $response->sendContent();
    $csv = ob_get_clean();
    expect($csv)->toContain("'=HYPERLINK")
        ->toContain("' \t+1+1")
        ->toContain("'@SUM")
        ->toContain("'-cmd")
        ->toContain('-3');
});
