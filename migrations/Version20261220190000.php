<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Most columns are dictated by the credential record of the WebAuthn bundle;
 * id, name, credential_id_hash and the two dates are ours.
 */
final class Version20261220190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add passkey table (WebAuthn credentials of the Web UI admin)';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->createTable('passkey');
        $table->addColumn('id', 'integer', ['autoincrement' => true]);
        $table->addColumn('name', 'string', ['length' => 100]);
        $table->addColumn('credential_id_hash', 'string', ['length' => 64]);
        $table->addColumn('created_at', 'datetime_immutable');
        $table->addColumn('last_used_at', 'datetime_immutable', ['notnull' => false]);
        $table->addColumn('public_key_credential_id', 'text');
        $table->addColumn('type', 'string', ['length' => 255]);
        $table->addColumn('transports', 'json');
        $table->addColumn('attestation_type', 'string', ['length' => 255]);
        $table->addColumn('trust_path', 'json');
        $table->addColumn('aaguid', 'text', ['length' => 36]);
        $table->addColumn('credential_public_key', 'text');
        $table->addColumn('user_handle', 'string', ['length' => 255]);
        $table->addColumn('counter', 'integer');
        $table->addColumn('other_ui', 'json', ['notnull' => false]);
        $table->addColumn('backup_eligible', 'boolean', ['notnull' => false]);
        $table->addColumn('backup_status', 'boolean', ['notnull' => false]);
        $table->addColumn('uv_initialized', 'boolean', ['notnull' => false]);
        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['credential_id_hash'], 'uniq_passkey_credential_id_hash');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('passkey');
    }
}
