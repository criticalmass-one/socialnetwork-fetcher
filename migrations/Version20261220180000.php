<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Runs before the code is switched. The old column stays, now optional, so the
 * previous release keeps working until the new one has proven itself.
 */
final class Version20261220180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add client.token_hash, filled from client.token, and make client.token optional';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE client ADD token_hash VARCHAR(64) DEFAULT NULL');
        $this->addSql('UPDATE client SET token_hash = SHA2(token, 256) WHERE token IS NOT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_C7440455B3BC57DA ON client (token_hash)');
        $this->addSql('ALTER TABLE client CHANGE token token VARCHAR(64) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX UNIQ_C7440455B3BC57DA ON client');
        $this->addSql('ALTER TABLE client DROP token_hash');
        $this->addSql('ALTER TABLE client CHANGE token token VARCHAR(64) NOT NULL');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
