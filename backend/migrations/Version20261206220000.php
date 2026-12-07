<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remember the delivery window announced in Lieferankündigung so the mail icon can reset when it shifts';
    }

    public function up(Schema $schema): void
    {
        $schemaManager = $this->connection->createSchemaManager();
        if (!$schemaManager->tablesExist(['delivery_order'])) {
            return;
        }

        $columns = $schemaManager->listTableColumns('delivery_order');
        if (!isset($columns['announcement_email_context'])) {
            $this->addSql('ALTER TABLE delivery_order ADD announcement_email_context JSON DEFAULT NULL');
        }
    }

    public function down(Schema $schema): void
    {
        $schemaManager = $this->connection->createSchemaManager();
        if (!$schemaManager->tablesExist(['delivery_order'])) {
            return;
        }

        $columns = $schemaManager->listTableColumns('delivery_order');
        if (isset($columns['announcement_email_context'])) {
            $this->addSql('ALTER TABLE delivery_order DROP announcement_email_context');
        }
    }
}
