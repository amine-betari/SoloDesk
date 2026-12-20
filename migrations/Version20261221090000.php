<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261221090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add company bank account details for sales document PDFs';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE company ADD bank_rib VARCHAR(100) DEFAULT NULL, ADD bank_swift VARCHAR(20) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE company DROP bank_rib, DROP bank_swift');
    }
}
