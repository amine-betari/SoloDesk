<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261219103000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remove SARL supplier expenses copied to supplier invoices';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
DELETE e
FROM expense e
INNER JOIN company c ON c.id = e.company_id
WHERE c.legal_form = 'SARL_AU'
  AND e.supplier IN ('LWS', 'ADK Media SARL')
SQL);
    }

    public function down(Schema $schema): void
    {
        // The source expense data is intentionally not recreated automatically.
    }
}
