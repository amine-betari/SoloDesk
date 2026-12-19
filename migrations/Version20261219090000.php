<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261219090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create supplier invoices for SARL companies';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE supplier_invoice (id INT AUTO_INCREMENT NOT NULL, company_id INT NOT NULL, supplier VARCHAR(255) NOT NULL, invoice_number VARCHAR(100) NOT NULL, issue_date DATE NOT NULL, due_date DATE DEFAULT NULL, amount_ht NUMERIC(12, 2) NOT NULL, vat_amount NUMERIC(12, 2) NOT NULL, total_ttc NUMERIC(12, 2) NOT NULL, currency VARCHAR(3) NOT NULL, exchange_rate_to_mad NUMERIC(12, 6) DEFAULT NULL, paid_amount NUMERIC(12, 2) NOT NULL, paid_at DATE DEFAULT NULL, attachment_path VARCHAR(255) DEFAULT NULL, attachment_original_name VARCHAR(255) DEFAULT NULL, notes LONGTEXT DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME DEFAULT NULL, INDEX IDX_SUPPLIER_INVOICE_COMPANY (company_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE supplier_invoice ADD CONSTRAINT FK_SUPPLIER_INVOICE_COMPANY FOREIGN KEY (company_id) REFERENCES company (id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE supplier_invoice');
    }
}
