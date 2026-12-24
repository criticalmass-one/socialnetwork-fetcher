<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add public_page_event.hits: one row per day instead of one per event, existing rows count once';
    }

    public function up(Schema $schema): void
    {
        $schema->getTable('public_page_event')
            ->addColumn('hits', 'integer', ['notnull' => true, 'default' => 1]);
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('public_page_event')->dropColumn('hits');
    }
}
