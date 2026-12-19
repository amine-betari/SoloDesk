<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261218213000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add payment tracking to expenses for SARL VAT recovery';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE expense ADD paid_amount NUMERIC(10, 2) DEFAULT '0.00' NOT NULL, ADD paid_at DATETIME DEFAULT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE expense DROP paid_amount, DROP paid_at');
    }
}
