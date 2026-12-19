<?php

declare(strict_types=1);

namespace App\Service;

final class MadCurrencyConverter
{
    public function convert(
        float $amount,
        string $currency,
        ?string $operationRate,
        float $defaultRate
    ): float {
        if ($currency === 'MAD') {
            return $amount;
        }

        $rate = $operationRate !== null && (float) $operationRate > 0
            ? (float) $operationRate
            : $defaultRate;

        return $amount * $rate;
    }
}
