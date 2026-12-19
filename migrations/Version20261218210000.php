<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261218210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add recoverable VAT amount to tracked expenses';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE expense ADD recoverable_vat_amount NUMERIC(10, 2) DEFAULT '0.00' NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE expense DROP recoverable_vat_amount');
    }
}
