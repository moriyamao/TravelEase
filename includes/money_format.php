<?php
/**
 * Money display helpers. Estimates are shown as a range (the estimate
 * ±20%), because a single number reads like a quote: "Est. PHP 2,000.00"
 * becomes "₱1,600.00 – ₱2,400.00". Totals and actual costs stay exact.
 */

const ESTIMATE_RANGE_SPREAD = 0.20;

const CURRENCY_SYMBOLS = [
    'PHP' => '₱', 'USD' => '$', 'EUR' => '€', 'GBP' => '£', 'JPY' => '¥', 'KRW' => '₩',
    'CNY' => 'CN¥', 'HKD' => 'HK$', 'SGD' => 'S$', 'THB' => '฿', 'VND' => '₫', 'IDR' => 'Rp',
    'MYR' => 'RM', 'TWD' => 'NT$', 'AUD' => 'A$', 'CAD' => 'C$', 'AED' => 'AED ', 'INR' => '₹',
];

/** "₱1,600.00" (symbol, or the code and a space for unknown currencies). */
function money_symbol(float $amount, string $currency): string
{
    $symbol = CURRENCY_SYMBOLS[$currency] ?? $currency . ' ';
    return $symbol . number_format($amount, 2);
}

/** [low, high] for an estimate, rounded to whole units when the amount is 100 or more. */
function estimate_bounds(float $amount): array
{
    $low = $amount * (1 - ESTIMATE_RANGE_SPREAD);
    $high = $amount * (1 + ESTIMATE_RANGE_SPREAD);
    if ($amount >= 100) {
        $low = floor($low);
        $high = ceil($high);
    }
    return [round($low, 2), round($high, 2)];
}

/** "₱1,600.00 – ₱2,400.00" for an estimate of 2,000; escaped for HTML. */
function money_range(float $amount, string $currency): string
{
    [$low, $high] = estimate_bounds($amount);
    return htmlspecialchars(money_symbol($low, $currency) . ' – ' . money_symbol($high, $currency), ENT_QUOTES, 'UTF-8');
}
