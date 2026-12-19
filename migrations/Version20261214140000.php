<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add scrape_creators_request (one row per ScrapeCreators request, for credit usage and cost)';
    }

    public function up(Schema $schema): void
    {
        $request = $schema->createTable('scrape_creators_request');
        $request->addColumn('id', 'integer', ['autoincrement' => true]);
        $request->addColumn('requested_at', 'datetime_immutable');
        $request->addColumn('endpoint', 'string', ['length' => 128]);
        $request->addColumn('handle', 'string', ['length' => 255, 'notnull' => false]);
        $request->addColumn('http_status', 'integer', ['notnull' => false]);
        $request->addColumn('credits', 'integer');
        $request->addColumn('error', 'text', ['notnull' => false]);
        $request->setPrimaryKey(['id']);
        $request->addIndex(['requested_at'], 'idx_scr_requested_at');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('scrape_creators_request');
    }
}
