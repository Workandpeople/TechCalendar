<?php

use App\Services\LotTemplateMapper;
use Tests\Support\LotTemplateFile;

it('normalizes both imported postal codes without changing the source cells', function (?string $input, ?string $expected) {
    $source = array_combine(LotTemplateMapper::HEADERS, LotTemplateFile::row([4 => $input, 10 => $input]));
    $row = (new LotTemplateMapper)->normalize(collect([['row_number' => 2, 'data' => $source]]))['appointments'][0];

    expect($row['postal_code'])->toBe($expected)
        ->and($row['beneficiary_postal_code'])->toBe($expected)
        ->and($row['warnings'])->toBe([])
        ->and($row['raw_payload'])->toBe($source);
})->with([
    'plain' => ['60110', '60110'],
    'surrounding spaces' => [' 60110 ', '60110'],
    'internal space' => ['60 110', '60110'],
    'multiple spaces' => [' 6 0 1 1 0 ', '60110'],
    'tabs and line breaks' => ["\t60\t110\r\n", '60110'],
    'nonbreaking spaces' => ["\u{00A0}60\u{00A0}110\u{00A0}", '60110'],
    'narrow nonbreaking spaces' => ["\u{202F}60\u{202F}110\u{202F}", '60110'],
    'thin spaces' => ["60\u{2009}110", '60110'],
    'leading zero' => [' 01 560 ', '01560'],
    'numeric spreadsheet cell without leading zero' => ['1 560', '01560'],
    'empty' => ['', null],
    'only whitespace' => [" \t\u{00A0}\u{202F}\n", null],
    'null' => [null, null],
]);

it('keeps genuinely invalid imported postal codes visible and blocking', function (string $input, string $expected) {
    $source = array_combine(LotTemplateMapper::HEADERS, LotTemplateFile::row([4 => $input, 10 => $input]));
    $row = (new LotTemplateMapper)->normalize(collect([['row_number' => 2, 'data' => $source]]))['appointments'][0];

    expect($row['postal_code'])->toBe($expected)
        ->and($row['beneficiary_postal_code'])->toBe($expected)
        ->and($row['warnings'])->toBe(['Code postal inspection invalide.', 'Code postal siège invalide.']);
})->with([
    'too many digits' => ['60 1100', '601100'],
    'letters' => ['60 A10', '60A10'],
    'punctuation' => ['60-110', '60-110'],
    'cedex suffix' => ['60110 CEDEX', '60110CEDEX'],
]);
