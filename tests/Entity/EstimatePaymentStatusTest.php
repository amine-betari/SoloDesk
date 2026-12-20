<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Constants\EstimateStatuses;
use App\Constants\InvoiceStatus;
use App\Entity\Estimate;
use App\Entity\SalesDocument;
use App\Entity\SalesDocumentItem;
use PHPUnit\Framework\TestCase;

final class EstimatePaymentStatusTest extends TestCase
{
    public function testEstimateIsAcceptedWhenAllLinkedInvoicesArePaid(): void
    {
        $estimate = (new Estimate())->setStatus(EstimateStatuses::SENT);
        $invoice = $this->createInvoice('100.00', InvoiceStatus::PAID);
        $estimate->addSalesDocument($invoice);

        self::assertTrue($estimate->acceptWhenAllLinkedInvoicesArePaid());
        self::assertSame(EstimateStatuses::ACCEPTED, $estimate->getStatus());
    }

    public function testEstimateStaysSentWhenOneLinkedInvoiceIsNotPaid(): void
    {
        $estimate = (new Estimate())->setStatus(EstimateStatuses::SENT);
        $paidInvoice = $this->createInvoice('100.00', InvoiceStatus::PAID);
        $unpaidInvoice = $this->createInvoice('50.00', InvoiceStatus::SENT);
        $estimate->addSalesDocument($paidInvoice);
        $estimate->addSalesDocument($unpaidInvoice);

        self::assertFalse($estimate->acceptWhenAllLinkedInvoicesArePaid());
        self::assertSame(EstimateStatuses::SENT, $estimate->getStatus());
    }

    private function createInvoice(string $amount, string $status): SalesDocument
    {
        $invoice = (new SalesDocument())
            ->setType(SalesDocument::TYPE_INVOICE)
            ->setStatus($status)
            ->setReference('INV-TEST');
        $invoice->addSalesDocumentItem(
            (new SalesDocumentItem())
                ->setDescription('Service')
                ->setQuantity('1.000')
                ->setUnitPrice($amount)
                ->setLineTotal($amount)
        );

        return $invoice;
    }
}
