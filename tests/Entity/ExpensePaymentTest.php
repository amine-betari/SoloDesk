<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Expense;
use PHPUnit\Framework\TestCase;

final class ExpensePaymentTest extends TestCase
{
    public function testExpenseStartsUnpaid(): void
    {
        $expense = new Expense();

        self::assertSame('0.00', $expense->getPaidAmount());
        self::assertNull($expense->getPaidAt());
    }

    public function testExpenseStoresPaymentDetails(): void
    {
        $paidAt = new \DateTimeImmutable('2026-12-18');
        $expense = (new Expense())
            ->setAmount('1000.00')
            ->setRecoverableVatAmount('200.00')
            ->setPaidAmount('500.00')
            ->setPaidAt($paidAt);

        self::assertSame('1000.00', $expense->getAmount());
        self::assertSame('200.00', $expense->getRecoverableVatAmount());
        self::assertSame('500.00', $expense->getPaidAmount());
        self::assertSame($paidAt, $expense->getPaidAt());
    }
}
