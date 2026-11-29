<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add neighbor_house_number to delivery_order for neighbor delivery';
    }

    public function up(Schema $schema): void
    {
        $schemaManager = $this->connection->createSchemaManager();
        if (!$schemaManager->tablesExist(['delivery_order'])) {
            return;
        }

        $columns = $schemaManager->listTableColumns('delivery_order');
        if (!isset($columns['neighbor_house_number'])) {
            $this->addSql('ALTER TABLE delivery_order ADD neighbor_house_number VARCHAR(64) DEFAULT NULL');
        }
    }

    public function down(Schema $schema): void
    {
        $schemaManager = $this->connection->createSchemaManager();
        if (!$schemaManager->tablesExist(['delivery_order'])) {
            return;
        }

        $columns = $schemaManager->listTableColumns('delivery_order');
        if (isset($columns['neighbor_house_number'])) {
            $this->addSql('ALTER TABLE delivery_order DROP neighbor_house_number');
        }
    }
}
