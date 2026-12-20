<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220171000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Synchronize commercial estimate references with their internal estimate';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            "UPDATE sales_document AS document
             INNER JOIN estimate AS estimate ON estimate.id = document.estimate_id
             SET document.reference = estimate.estimate_number
             WHERE document.type = 'estimate'"
        );
    }

    public function down(Schema $schema): void
    {
        // The previous commercial-document references are not recoverable automatically.
    }
}
