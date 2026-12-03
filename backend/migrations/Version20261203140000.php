<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261203140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Replace delivery_order.courier_comment text with courier_comments JSON list';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE delivery_order ADD courier_comments JSON DEFAULT NULL');
        $this->addSql(<<<'SQL'
            UPDATE delivery_order
            SET courier_comments = CASE
                WHEN courier_comment IS NOT NULL AND TRIM(courier_comment) <> ''
                    THEN JSON_ARRAY(JSON_OBJECT(
                        'id', REPLACE(UUID(), '-', ''),
                        'text', courier_comment
                    ))
                ELSE JSON_ARRAY()
            END
        SQL);
        $this->addSql('ALTER TABLE delivery_order MODIFY courier_comments JSON NOT NULL');
        $this->addSql('ALTER TABLE delivery_order DROP courier_comment');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE delivery_order ADD courier_comment LONGTEXT DEFAULT NULL');
        $this->addSql(<<<'SQL'
            UPDATE delivery_order
            SET courier_comment = NULLIF(
                TRIM(BOTH ' ' FROM COALESCE(
                    JSON_UNQUOTE(JSON_EXTRACT(courier_comments, '$[0].text')),
                    ''
                )),
                ''
            )
        SQL);
        $this->addSql('ALTER TABLE delivery_order DROP courier_comments');
    }
}