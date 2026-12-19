<?php

declare(strict_types=1);

namespace AppTestsEntity;

use AppEntitySupplierInvoice;
use PHPUnitFrameworkTestCase;

final class SupplierInvoiceTest extends TestCase
{
    public function testSupplierInvoiceComputesPaymentStatus(): void
    {
        $invoice = (new SupplierInvoice())
            ->setAmountHt('100.00')
            ->setVatAmount('20.00')
            ->setTotalTtc('120.00');

        self::assertSame(SupplierInvoice::STATUS_UNPAID, $invoice->getStatus());

        $invoice->setPaidAmount('60.00');
        self::assertSame(SupplierInvoice::STATUS_PARTIALLY_PAID, $invoice->getStatus());

        $invoice->setPaidAmount('120.00');
        self::assertSame(SupplierInvoice::STATUS_PAID, $invoice->getStatus());
    }
}
