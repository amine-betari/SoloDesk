<?php

declare(strict_types=1);

namespace App\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

final class ClientAddressExtension extends AbstractExtension
{
    public function getFilters(): array
    {
        return [
            new TwigFilter('pdf_client_address', [$this, 'formatAddress']),
            new TwigFilter('pdf_client_display_name', [$this, 'displayName']),
            new TwigFilter('pdf_number', [$this, 'formatNumber']),
        ];
    }

    public function formatNumber(float|int|string|null $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        $formatted = number_format((float) $value, 2, ',', ' ');

        return rtrim(rtrim($formatted, '0'), ',');
    }

    public function displayName(?string $address, ?string $clientName): string
    {
        $name = trim((string) $clientName);

        if ($address === null || $name === '') {
            return $name;
        }

        $address = preg_replace('/<\s*\/p\s*>/i', "\n", $address) ?? $address;
        $address = preg_replace('/<br\s*\/?\s*>/i', "\n", $address) ?? $address;
        $address = strip_tags($address);
        $lines = preg_split('/\R/u', html_entity_decode($address, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?: [];

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line !== '' && preg_match('/^' . preg_quote($name, '/') . '(?:\s|$)/iu', $line) === 1) {
                return $line;
            }
        }

        return $name;
    }

    public function formatAddress(?string $address, ?string $clientName): string
    {
        if ($address === null || trim($address) === '') {
            return '';
        }

        $address = preg_replace('/<\s*\/p\s*>/i', "\n", $address) ?? $address;
        $address = preg_replace('/<br\s*\/?>/i', "\n", $address) ?? $address;
        $address = strip_tags($address);
        $lines = preg_split('/\R/u', html_entity_decode($address, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?: [];
        $name = trim((string) $clientName);
        $formattedLines = [];

        foreach ($lines as $line) {
            $line = trim($line);
            $isClientNameLine = $name !== ''
                && preg_match('/^' . preg_quote($name, '/') . '(?:\s|$)/iu', $line) === 1;

            if ($line === '' || $isClientNameLine) {
                continue;
            }
            $formattedLines[] = $line;
        }

        return implode("\n", $formattedLines);
    }
}
