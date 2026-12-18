<?php

use App\Services\GlobalPlus\InvoiceCustomerNumber;

it('extracts only an unambiguous customer number from invoice text', function (string $text, ?string $expected) {
    expect(InvoiceCustomerNumber::extract($text))->toBe($expected);
})->with([
    ["FACTURE : 2026-7075\nNuméro Client : YNT-2024-9180     Siret : 123456789\nDevis n° 9180", 'YNT-2024-9180'],
    ["N° CLIENT : 00001-02-c\nN° CLIENT : 00001-02-c", '00001-02-c'],
    ['NUMERO CLIENT:ABC/2025_01', 'ABC/2025_01'],
    ['Numéro Client : 00000017', '00000017'],
    ["Numéro Client : A-001\nNuméro Client : B-002", null],
    ['Numéro Client : A-001    Numéro Client : B-002', null],
    ["FACTURE : 2026-7075\nNuméro Client :\nDevis n° 9180", null],
    ['Numéro de facture : 101010', null],
    ['Numéro Client : 01/01/2025', null],
    ['Numéro Client : 123<script>', null],
    ['Numéro Client : '.str_repeat('1', 46), null],
    ['', null],
]);
