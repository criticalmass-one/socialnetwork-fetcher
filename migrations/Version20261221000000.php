<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261221000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Drop profile.rss_app_feed_id: RSS.app is no longer used';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->getTable('profile');
        $table->dropIndex('IDX_PROFILE_RSS_APP_FEED_ID');
        $table->dropColumn('rss_app_feed_id');
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable('profile');
        $table->addColumn('rss_app_feed_id', 'string', ['length' => 64, 'notnull' => false]);
        $table->addIndex(['rss_app_feed_id'], 'IDX_PROFILE_RSS_APP_FEED_ID');
    }
}
