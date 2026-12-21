<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261221010000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Drop client.token: only token_hash is used since Version20261220180000, the plaintext values are gone';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->getTable('client');

        if ($table->hasIndex('UNIQ_C74404555F37A13B')) {
            $table->dropIndex('UNIQ_C74404555F37A13B');
        }

        $table->dropColumn('token');
    }

    public function down(Schema $schema): void
    {
        // The column comes back empty: the plaintext tokens cannot be restored.
        $table = $schema->getTable('client');
        $table->addColumn('token', 'string', ['length' => 64, 'notnull' => false]);
        $table->addUniqueIndex(['token'], 'UNIQ_C74404555F37A13B');
    }
}
