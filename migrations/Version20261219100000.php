<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261219100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Copy existing SARL supplier expenses to supplier invoices';
    }

    public function up(Schema $schema): void
    {
        // Keep the original expenses until the supplier-invoice data has been verified.
        $this->addSql(<<<'SQL'
INSERT INTO supplier_invoice (
    company_id,
    supplier,
    invoice_number,
    issue_date,
    due_date,
    amount_ht,
    vat_amount,
    total_ttc,
    currency,
    exchange_rate_to_mad,
    paid_amount,
    paid_at,
    attachment_path,
    attachment_original_name,
    notes,
    created_at,
    updated_at
)
SELECT
    e.company_id,
    e.supplier,
    CASE
        WHEN e.supplier = 'ADK Media SARL' THEN CONCAT('ADK-', e.id)
        ELSE CONCAT('LWS-', DATE_FORMAT(e.spent_at, '%Y%m%d'), '-', e.id)
    END,
    DATE(e.spent_at),
    NULL,
    ROUND(CAST(e.amount AS DECIMAL(12, 2)) - CAST(e.recoverable_vat_amount AS DECIMAL(12, 2)), 2),
    e.recoverable_vat_amount,
    e.amount,
    e.currency,
    e.exchange_rate_to_mad,
    e.paid_amount,
    DATE(e.paid_at),
    NULL,
    NULL,
    CONCAT('Importe depuis la charge #', e.id, '. ', COALESCE(e.notes, '')),
    e.created_at,
    e.updated_at
FROM expense e
INNER JOIN company c ON c.id = e.company_id
WHERE c.legal_form = 'SARL_AU'
  AND e.supplier IN ('LWS', 'ADK Media SARL')
  AND NOT EXISTS (
      SELECT 1
      FROM supplier_invoice si
      WHERE si.company_id = e.company_id
        AND si.invoice_number = CASE
            WHEN e.supplier = 'ADK Media SARL' THEN CONCAT('ADK-', e.id)
            ELSE CONCAT('LWS-', DATE_FORMAT(e.spent_at, '%Y%m%d'), '-', e.id)
        END
  )
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
DELETE si
FROM supplier_invoice si
INNER JOIN company c ON c.id = si.company_id
WHERE c.legal_form = 'SARL_AU'
  AND (si.invoice_number LIKE 'LWS-%' OR si.invoice_number LIKE 'ADK-%')
  AND si.notes LIKE 'Importe depuis la charge #%'
SQL);
    }
}
