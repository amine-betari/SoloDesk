<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Client;
use App\Entity\Company;
use App\Entity\SalesDocument;
use App\Entity\SalesDocumentItem;
use App\Service\AmountInWords;
use App\Service\SalesDocumentWordGenerator;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class SalesDocumentWordGeneratorTest extends TestCase
{
    public function testItGeneratesAnInvoiceWithCompanyClientItemsAndBankDetails(): void
    {
        $company = (new Company())
            ->setName('STE ATLASSYNC SARL')
            ->setAddress('Hay Agdal Residence SehB El Kheil, Bloc C, immeuble 15, appartement N C.')
            ->setCity('Oujda')
            ->setCountry('MAROC')
            ->setPhone('00212 6 70 42 98 14')
            ->setEmail('contact@atlas-sync.com')
            ->setRcNumber('45367')
            ->setIce('003847468000029')
            ->setFiscalId('71752417')
            ->setTaxProfessional('11302513')
            ->setBankRib('157 570 2121150257600000 51')
            ->setBankSwift('BCPOMAMC');

        $client = (new Client())
            ->setName('AFMA')
            ->setAddress('<p>AFMA Group</p><p>22, Boulevard Moulay Youssef</p><p>Casablanca</p>')
            ->setCountry('MAROC');
        $client->setCurrency('MAD');

        $document = (new SalesDocument())
            ->setClient($client)
            ->setCompany($company)
            ->setType(SalesDocument::TYPE_INVOICE)
            ->setReference('01/1226')
            ->setInvoiceDate(new \DateTimeImmutable('2026-12-03'))
            ->setTaxApplied(true)
            ->setVatRate(20.0);

        $item = (new SalesDocumentItem())
            ->setDescription('<p>Analyse et traitement des incidents</p><ul><li>Suivi des attestations</li></ul>')
            ->setUnitPrice('1800.00')
            ->setQuantity('2');
        $document->addSalesDocumentItem($item);

        $path = (new SalesDocumentWordGenerator(new AmountInWords()))->generate($document);

        try {
            self::assertFileExists($path);

            $archive = new ZipArchive();
            self::assertSame(true, $archive->open($path));
            $xml = $archive->getFromName('word/document.xml');
            $footerXml = $archive->getFromName('word/footer1.xml');
            $archive->close();

            self::assertIsString($xml);
            self::assertIsString($footerXml);
            self::assertStringContainsString('STE ATLASSYNC SARL', $xml);
            self::assertStringContainsString('01/1226', $xml);
            self::assertStringContainsString('AFMA Group', $xml);
            self::assertStringContainsString('BCPOMAMC', $xml);
            self::assertStringContainsString('Hay Agdal Residence', $footerXml);
            self::assertStringContainsString('Oujda', $footerXml);
            self::assertStringContainsString('11302513', $footerXml);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}
