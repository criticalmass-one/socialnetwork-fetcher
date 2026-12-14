<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add app_setting (admin-editable settings, e.g. the smart fetch bounds)';
    }

    public function up(Schema $schema): void
    {
        $setting = $schema->createTable('app_setting');
        $setting->addColumn('name', 'string', ['length' => 64]);
        $setting->addColumn('value', 'text', ['notnull' => false]);
        $setting->setPrimaryKey(['name']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('app_setting');
    }
}
