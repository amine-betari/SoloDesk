<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Client;
use App\Entity\Company;
use App\Entity\SalesDocument;
use App\Entity\SalesDocumentItem;
use PhpOffice\PhpWord\Element\Section;
use PhpOffice\PhpWord\Element\Cell;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\SimpleType\Jc;

final class SalesDocumentWordGenerator
{
    private const DARK = '555555';
    private const LIGHT_GREY = 'F2F2F2';
    private const REF_GREEN = 'D9EFD0';

    public function __construct(private readonly AmountInWords $amountInWords)
    {
    }

    public function generate(SalesDocument $salesDocument): string
    {
        $company = $salesDocument->getCompany();
        if ($company === null) {
            throw new \RuntimeException('Le document doit être associé à une entreprise.');
        }

        $word = new PhpWord();
        $word->setDefaultFontName('Arial');
        $word->setDefaultFontSize(9);
        $word->addTitle($salesDocument->isEstimate() ? 'Devis' : 'Facture', 1);

        $section = $word->addSection([
            'paperSize' => 'A4',
            'marginTop' => 900,
            'marginRight' => 900,
            'marginBottom' => 900,
            'marginLeft' => 900,
            'headerHeight' => 500,
            'footerHeight' => 500,
        ]);

        $this->addHeader($section, $salesDocument, $company);
        $this->addClientBlock($section, $salesDocument->getResolvedClient());
        $section->addTextBreak(1);
        $section->addText(
            $salesDocument->isEstimate()
                ? 'Nous vous remercions de l’intérêt que vous avez manifesté pour nos services d’ingénierie :'
                : 'Nous vous remercions de l’intérêt que vous avez manifesté pour nos services :',
            ['name' => 'Courier New', 'size' => 8, 'bold' => true],
            ['spaceAfter' => 120]
        );

        $this->addItemsTable($section, $salesDocument);
        $this->addTotals($section, $salesDocument);
        $this->addPaymentBlock($section, $salesDocument, $company);
        $this->addFooter($section, $company);

        $file = tempnam(sys_get_temp_dir(), 'solodesk-word-');
        if ($file === false) {
            throw new \RuntimeException('Impossible de créer le fichier Word temporaire.');
        }

        $writer = \PhpOffice\PhpWord\IOFactory::createWriter($word, 'Word2007');
        $writer->save($file);

        return $file;
    }

    private function addHeader(Section $section, SalesDocument $salesDocument, Company $company): void
    {
        $table = $section->addTable(['borderSize' => 0, 'borderColor' => 'FFFFFF', 'cellMargin' => 0]);
        $table->addRow();
        $left = $table->addCell(5600, ['borderSize' => 0, 'borderColor' => 'FFFFFF']);
        $right = $table->addCell(4400, ['borderSize' => 0, 'borderColor' => 'FFFFFF']);

        $left->addText($company->getName() ?? '', ['bold' => true, 'size' => 12]);
        $left->addTextBreak(2);
        $left->addText('N° : ' . ($salesDocument->getReference() ?? ''), ['bold' => true, 'size' => 9]);

        $right->addText(
            $salesDocument->isEstimate() ? 'Devis' : 'Facture',
            ['size' => 20, 'bold' => false],
            ['alignment' => Jc::RIGHT, 'spaceAfter' => 220]
        );
        $right->addText(
            'Date : ' . ($salesDocument->getInvoiceDate() ?? $salesDocument->getCreatedAt())?->format('d/m/Y'),
            ['bold' => true, 'size' => 9],
            ['alignment' => Jc::RIGHT]
        );
    }

    private function addClientBlock(Section $section, ?Client $client): void
    {
        $layout = $section->addTable(['borderSize' => 0, 'borderColor' => 'FFFFFF', 'cellMargin' => 0]);
        $layout->addRow();
        $layout->addCell(5600, ['borderSize' => 0, 'borderColor' => 'FFFFFF']);
        $right = $layout->addCell(4400, ['borderSize' => 0, 'borderColor' => 'FFFFFF']);

        $table = $right->addTable(['borderSize' => 12, 'borderColor' => '777777', 'cellMargin' => 100]);
        $table->addRow();
        $cell = $table->addCell(4400, ['valign' => 'center']);
        $addressLines = $this->clientAddressLines($client);
        $displayName = $client?->getName() ?? '';
        if ($displayName !== '' && isset($addressLines[0]) && mb_strtolower(trim($addressLines[0])) === 'afma group') {
            $displayName = $addressLines[0];
            array_shift($addressLines);
        }
        $cell->addText($displayName, ['bold' => true, 'size' => 11], ['alignment' => Jc::CENTER]);

        foreach ($addressLines as $line) {
            $cell->addText($line, ['size' => 9], ['alignment' => Jc::CENTER, 'spaceAfter' => 0]);
        }
    }

    /** @return list<string> */
    private function clientAddressLines(?Client $client): array
    {
        if ($client === null || $client->getAddress() === null) {
            return [];
        }

        $address = html_entity_decode($client->getAddress(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $address = preg_replace('/<\s*br\s*\/?>|<\s*\/p\s*>|<\s*\/div\s*>/i', "\n", $address) ?? $address;
        $address = strip_tags($address);
        $lines = preg_split('/\R/u', trim($address)) ?: [];
        $name = mb_strtolower(trim($client->getName() ?? ''));
        if ($name !== '' && isset($lines[0]) && mb_strtolower(trim($lines[0])) === $name) {
            array_shift($lines);
        }

        return array_values(array_filter(array_map('trim', $lines), static fn (string $line): bool => $line !== ''));
    }

    private function addItemsTable(Section $section, SalesDocument $salesDocument): void
    {
        $table = $section->addTable([
            'borderSize' => 8,
            'borderColor' => '222222',
            'cellMargin' => 80,
            'alignment' => Jc::CENTER,
        ]);
        $table->addRow(0, ['tblHeader' => true]);
        foreach ([
            ['Réf', 1200],
            ['Description', 5200],
            ['PU (HT)', 1600],
            ['Qté', 1000],
            ['Total (HT)', 2200],
        ] as [$label, $width]) {
            $cell = $table->addCell($width, ['bgColor' => self::DARK, 'valign' => 'center']);
            $cell->addText($label, ['color' => 'FFFFFF', 'bold' => true, 'size' => 8], ['alignment' => Jc::CENTER]);
        }

        $reference = 1;
        foreach ($salesDocument->getSalesDocumentItems() as $item) {
            $row = $table->addRow();
            $ref = $row->addCell(1200, ['valign' => 'center']);
            $ref->addText((string) $reference, ['size' => 9], ['alignment' => Jc::CENTER]);
            $this->setCellBackground($ref, self::REF_GREEN);

            $description = $row->addCell(5200, ['valign' => 'center']);
            $this->addDescription($description, $item);

            $unitPrice = (float) ($item->getUnitPrice() ?? 0);
            $quantity = (float) ($item->getQuantity() ?? 0);
            $lineTotal = $unitPrice * $quantity;
            $this->addCenteredCellText($row->addCell(1600, ['valign' => 'center']), $this->formatAmount($unitPrice, $salesDocument));
            $this->addCenteredCellText($row->addCell(1000, ['valign' => 'center']), $this->formatQuantity($item->getQuantity()));
            $this->addCenteredCellText($row->addCell(2200, ['valign' => 'center']), $this->formatAmount($lineTotal, $salesDocument));
            ++$reference;
        }
    }

    private function addDescription(Cell $cell, SalesDocumentItem $item): void
    {
        $lines = $this->descriptionLines($item->getDescription() ?? '');
        foreach ($lines as $line) {
            $cell->addText('•  ' . $line, ['bold' => true, 'size' => 8], ['spaceAfter' => 0]);
        }
    }

    /** @return list<string> */
    private function descriptionLines(string $description): array
    {
        $decoded = html_entity_decode($description, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $decoded = preg_replace('/<\s*br\s*\/?>/i', "\n", $decoded) ?? $decoded;
        $decoded = preg_replace('/<\s*\/p\s*>|<\s*\/div\s*>/i', "\n", $decoded) ?? $decoded;
        $decoded = preg_replace('/<\s*\/li\s*>/i', "\n", $decoded) ?? $decoded;
        $decoded = strip_tags($decoded);
        $decoded = preg_replace('/[ \t]+/u', ' ', $decoded) ?? $decoded;

        $lines = preg_split('/\R/u', $decoded) ?: [];
        return array_values(array_filter(array_map(static function (string $line): string {
            return trim(ltrim($line, "•-–— \t"));
        }, $lines), static fn (string $line): bool => $line !== ''));
    }

    private function addTotals(Section $section, SalesDocument $salesDocument): void
    {
        $table = $section->addTable(['borderSize' => 0, 'cellMargin' => 60]);
        $this->addTotalRow($table, 'Total HT', $this->formatAmount($salesDocument->getTotalHT(), $salesDocument), false);
        $this->addTotalRow($table, 'TVA (' . $this->formatRate($salesDocument->getVatRate()) . '%)', $this->formatAmount($salesDocument->getTotalTTC() - $salesDocument->getTotalHT(), $salesDocument), false);
        $this->addTotalRow($table, 'Total TTC', $this->formatAmount($salesDocument->getTotalTTC(), $salesDocument), true);
    }

    private function addTotalRow(\PhpOffice\PhpWord\Element\Table $table, string $label, string $amount, bool $emphasized): void
    {
        $table->addRow();
        $table->addCell(7000, ['borderSize' => 0])->addText($label, ['bold' => true, 'size' => 9], ['alignment' => Jc::RIGHT]);
        $cell = $table->addCell(3000, ['bgColor' => $emphasized ? self::DARK : self::LIGHT_GREY]);
        $cell->addText($amount, ['bold' => true, 'color' => $emphasized ? 'FFFFFF' : '555555', 'size' => 9], ['alignment' => Jc::RIGHT]);
    }

    private function addPaymentBlock(Section $section, SalesDocument $salesDocument, Company $company): void
    {
        $section->addTextBreak(1);
        $section->addText(
            'Arrêté la présente ' . ($salesDocument->isEstimate() ? 'proposition' : 'facture') . ' à la somme de',
            ['name' => 'Courier New', 'size' => 8, 'italic' => true]
        );
        $section->addText(
            '•  ' . mb_strtoupper($this->amountInWords->french($salesDocument->getTotalTTC(), $salesDocument->getResolvedCurrency('MAD')) . ' TTC'),
            ['name' => 'Courier New', 'size' => 8, 'bold' => true, 'italic' => true]
        );

        if (!$salesDocument->isEstimate()) {
            $section->addTextBreak(1);
            $section->addText('Règlement à effectuer à l’ordre de : ' . ($company->getName() ?? ''), ['size' => 9]);
            if ($company->getBankRib() !== null || $company->getBankSwift() !== null) {
                $section->addText('Par virement au compte :', ['size' => 9]);
                if ($company->getBankRib() !== null && $company->getBankRib() !== '') {
                    $section->addText('RIB : ' . $company->getBankRib(), ['size' => 9, 'bold' => true]);
                }
                if ($company->getBankSwift() !== null && $company->getBankSwift() !== '') {
                    $section->addText('Code Swift : ' . $company->getBankSwift(), ['size' => 9, 'bold' => true]);
                }
            }
        }
    }

    private function addFooter(Section $section, Company $company): void
    {
        $footer = $section->addFooter();
        $footer->addLine(['weight' => 1, 'width' => 480, 'height' => 0, 'color' => '777777']);
        $footer->addText($company->getName() ?? '', ['bold' => true, 'size' => 8], ['alignment' => Jc::CENTER, 'spaceAfter' => 0]);
        $companyAddress = $this->plainText($company->getAddress() ?? '');
        $location = trim($companyAddress . ($company->getCity() ? ', ' . $company->getCity() : '') . ($company->getCountry() ? ' - ' . $company->getCountry() : ''));
        if ($location !== '') {
            $footer->addText($location, ['size' => 7], ['alignment' => Jc::CENTER, 'spaceAfter' => 0]);
        }
        $contact = array_filter([
            $company->getPhone() ? 'Tél : ' . $company->getPhone() : null,
            $company->getEmail() ? 'Email : ' . $company->getEmail() : null,
        ]);
        if ($contact !== []) {
            $footer->addText(implode(' - ', $contact), ['size' => 7], ['alignment' => Jc::CENTER, 'spaceAfter' => 0]);
        }
        $legal = array_filter([
            $company->getRcNumber() ? 'RC : ' . $company->getRcNumber() : null,
            $company->getIce() ? 'ICE : ' . $company->getIce() : null,
            $company->getFiscalId() ? 'IF : ' . $company->getFiscalId() : null,
            $company->getTaxProfessional() ? 'Taxe professionnelle : ' . $company->getTaxProfessional() : null,
        ]);
        if ($legal !== []) {
            $footer->addText(implode(' - ', $legal), ['size' => 7], ['alignment' => Jc::CENTER, 'spaceAfter' => 0]);
        }
    }

    private function addCenteredCellText(Cell $cell, string $value): void
    {
        $cell->addText($value, ['size' => 8], ['alignment' => Jc::CENTER]);
    }

    private function setCellBackground(Cell $cell, string $color): void
    {
        $cell->getStyle()->setBgColor($color);
    }

    private function formatAmount(float $amount, SalesDocument $salesDocument): string
    {
        return number_format($amount, 2, ',', ' ') . ' ' . $salesDocument->getResolvedCurrency('MAD');
    }

    private function formatQuantity(?string $quantity): string
    {
        $value = (float) ($quantity ?? 0);
        return fmod($value, 1.0) === 0.0
            ? (string) (int) $value
            : rtrim(rtrim(number_format($value, 3, ',', ' '), '0'), ',');
    }

    private function formatRate(float $rate): string
    {
        return fmod($rate, 1.0) === 0.0 ? (string) (int) $rate : rtrim(rtrim(number_format($rate, 2, ',', ' '), '0'), ',');
    }

    private function plainText(string $value): string
    {
        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = preg_replace('/<\s*br\s*\/?>|<\s*\/p\s*>|<\s*\/div\s*>/i', "\n", $value) ?? $value;
        $value = strip_tags($value);
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return trim($value);
    }
}
