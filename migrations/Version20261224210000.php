<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add client.read_only';
    }

    public function up(Schema $schema): void
    {
        $schema->getTable('client')
            ->addColumn('read_only', 'boolean', ['notnull' => true, 'default' => false]);
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('client')->dropColumn('read_only');
    }
}
