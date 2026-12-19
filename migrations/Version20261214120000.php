<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add profile.fetch_mode and profile.fetch_interval_hours (per-profile fetch schedule: smart or fixed interval)';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->getTable('profile');
        $table->addColumn('fetch_mode', 'string', ['length' => 16, 'notnull' => false]);
        $table->addColumn('fetch_interval_hours', 'integer', ['notnull' => false]);
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable('profile');
        $table->dropColumn('fetch_interval_hours');
        $table->dropColumn('fetch_mode');
    }
}
