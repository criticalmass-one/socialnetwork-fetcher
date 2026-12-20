<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add bright_data_snapshot (one row per collection requested at Bright Data)';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->createTable('bright_data_snapshot');
        $table->addColumn('id', 'integer', ['autoincrement' => true]);
        $table->addColumn('snapshot_id', 'string', ['length' => 64, 'notnull' => false]);
        $table->addColumn('network', 'string', ['length' => 64]);
        $table->addColumn('profile_urls', 'json');
        $table->addColumn('requested_at', 'datetime_immutable');
        $table->addColumn('finished_at', 'datetime_immutable', ['notnull' => false]);
        $table->addColumn('status', 'string', ['length' => 16]);
        $table->addColumn('records', 'integer', ['notnull' => false]);
        $table->addColumn('error', 'text', ['notnull' => false]);
        $table->setPrimaryKey(['id']);
        $table->addIndex(['status'], 'idx_bds_status');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('bright_data_snapshot');
    }
}
