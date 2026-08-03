<?php

function currencySymbol($currencyCode) {
    $code = strtoupper(trim((string)$currencyCode));
    $symbols = [
        'USD' => '$',
        'EUR' => '€',
        'GBP' => '£',
        'CNY' => '¥',
        'JPY' => '¥',
        'SGD' => 'S$',
        'BDT' => '৳',
        'INR' => '₹',
    ];

    return $symbols[$code] ?? ($code !== '' ? $code . ' ' : '৳');
}

function formatCurrency($amount, $currencyCode = 'BDT', $decimals = 2) {
    return currencySymbol($currencyCode) . number_format((float)$amount, $decimals);
}
