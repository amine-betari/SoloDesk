<?php

declare(strict_types=1);

namespace App\Service;

final class AmountInWords
{
    public function french(float $amount, string $currency): string
    {
        $whole = (int) floor($amount);
        $cents = (int) round(($amount - $whole) * 100);
        if ($cents === 100) {
            ++$whole;
            $cents = 0;
        }

        $formatter = new \NumberFormatter('fr_FR', \NumberFormatter::SPELLOUT);
        $wholeWords = $formatter->format($whole);
        if (!is_string($wholeWords)) {
            return number_format($amount, 2, ',', ' ') . ' ' . $currency;
        }

        $result = ucfirst($wholeWords) . ' ' . $this->currencyLabel($currency, $whole);
        if ($cents > 0) {
            $centWords = $formatter->format($cents);
            $result .= ' et ' . (is_string($centWords) ? $centWords : (string) $cents) . ' centimes';
        }

        return $result;
    }

    private function currencyLabel(string $currency, int $amount): string
    {
        return match (strtoupper($currency)) {
            'MAD' => $amount === 1 ? 'dirham' : 'dirhams',
            'EUR' => $amount === 1 ? 'euro' : 'euros',
            'USD' => $amount === 1 ? 'dollar' : 'dollars',
            default => strtoupper($currency),
        };
    }
}
