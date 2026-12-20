<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Normalize invoice and estimate references to the monthly NN/MMYY format';
    }

    public function up(Schema $schema): void
    {
        $this->normalizeEstimates();
        $this->normalizeInvoices();
        $this->normalizeCommercialEstimates();
    }

    public function down(Schema $schema): void
    {
        // Historical reference values cannot be reconstructed automatically.
    }

    private function normalizeEstimates(): void
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, company_id, estimate_number, start_date, created_at FROM estimate ORDER BY COALESCE(start_date, created_at), id'
        );
        $references = $this->buildReferences($rows, 'estimate_number', 'start_date', false);

        foreach ($rows as $row) {
            $this->addSql(
                'UPDATE estimate SET estimate_number = :reference WHERE id = :id',
                ['reference' => '__reference_migration_' . $row['id'], 'id' => $row['id']]
            );
        }

        foreach ($references as $id => $reference) {
            $this->addSql(
                'UPDATE estimate SET estimate_number = :reference WHERE id = :id',
                ['reference' => $reference, 'id' => $id]
            );
        }
    }

    private function normalizeInvoices(): void
    {
        $rows = $this->connection->fetchAllAssociative(
            "SELECT id, company_id, reference, invoice_date, created_at FROM sales_document WHERE type = 'invoice' ORDER BY COALESCE(invoice_date, created_at), id"
        );
        $references = $this->buildReferences($rows, 'reference', 'invoice_date', true);

        foreach ($references as $id => $reference) {
            $this->addSql(
                'UPDATE sales_document SET reference = :reference WHERE id = :id',
                ['reference' => $reference, 'id' => $id]
            );
        }
    }

    private function normalizeCommercialEstimates(): void
    {
        $rows = $this->connection->fetchAllAssociative(
            "SELECT id, estimate_id, reference FROM sales_document WHERE type = 'estimate' ORDER BY id"
        );
        $estimateReferences = $this->connection->fetchAllKeyValue('SELECT id, estimate_number FROM estimate');
        $standaloneRows = [];

        foreach ($rows as $row) {
            $estimateId = $row['estimate_id'];
            if ($estimateId !== null && isset($estimateReferences[$estimateId])) {
                $this->addSql(
                    'UPDATE sales_document SET reference = :reference WHERE id = :id',
                    ['reference' => $estimateReferences[$estimateId], 'id' => $row['id']]
                );
                continue;
            }

            $standaloneRows[] = $row;
        }

        if ($standaloneRows === []) {
            return;
        }

        $standaloneRows = $this->connection->fetchAllAssociative(
            "SELECT id, company_id, reference, created_at FROM sales_document WHERE type = 'estimate' AND estimate_id IS NULL ORDER BY created_at, id"
        );
        $references = $this->buildReferences($standaloneRows, 'reference', 'created_at', true);
        foreach ($references as $id => $reference) {
            $this->addSql(
                'UPDATE sales_document SET reference = :reference WHERE id = :id',
                ['reference' => $reference, 'id' => $id]
            );
        }
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<int|string, string>
     */
    private function buildReferences(array $rows, string $referenceColumn, string $dateColumn, bool $companyScoped): array
    {
        /** @var array<string, array<int, bool>> $used */
        $used = [];
        /** @var array<int|string, string> $result */
        $result = [];

        foreach ($rows as $row) {
            $dateValue = $row[$dateColumn] ?? $row['created_at'] ?? null;
            $date = is_string($dateValue) ? new \DateTimeImmutable($dateValue) : new \DateTimeImmutable();
            $monthYear = $date->format('my');
            $key = ($companyScoped ? (string) ($row['company_id'] ?? 'global') . '|' : '') . $monthYear;
            $number = $this->extractNumber($row[$referenceColumn] ?? null, $monthYear);

            if ($number === null || isset($used[$key][$number])) {
                $number = 1;
                while (isset($used[$key][$number])) {
                    ++$number;
                }
            }

            $used[$key][$number] = true;
            $result[$row['id']] = sprintf('%02d/%s', $number, $monthYear);
        }

        return $result;
    }

    private function extractNumber(mixed $reference, string $monthYear): ?int
    {
        if (!is_string($reference)) {
            return null;
        }

        if (preg_match('/^(\d+)\/(\d{4})$/', $reference, $matches) === 1) {
            return $matches[2] === $monthYear ? (int) $matches[1] : null;
        }

        if (preg_match('/(?:^|[^0-9])(\d+)\/(\d{2})(\d{2,4})(?:[^0-9]|$)/', $reference, $matches) !== 1) {
            return null;
        }

        $referenceMonthYear = $matches[2] . substr($matches[3], -2);

        return $referenceMonthYear === $monthYear ? (int) $matches[1] : null;
    }
}
