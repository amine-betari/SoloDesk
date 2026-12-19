<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261218220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add SARL exchange rates to payments and expenses';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE expense ADD exchange_rate_to_mad NUMERIC(12, 6) DEFAULT NULL');
        $this->addSql('ALTER TABLE payment ADD exchange_rate_to_mad NUMERIC(12, 6) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE expense DROP exchange_rate_to_mad');
        $this->addSql('ALTER TABLE payment DROP exchange_rate_to_mad');
    }
}
