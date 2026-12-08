<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Allow dots in Instagram usernames in the instagram_profile URL validation
 * pattern. Instagram handles may contain periods (e.g. "torsten.franz.lg");
 * the previous username character class [A-Za-z0-9\-_] rejected them, which
 * blocked POST /profiles and change-identifier for such handles even though
 * dotted profiles already existed in the DB via import.
 */
final class Version20260713120000 extends AbstractMigration
{
    private const NEW_PATTERN = '#^https?://(www\.)?instagram\.[A-Za-z]{2,3}/[A-Za-z0-9._\-]{5,}/?$#i';
    private const OLD_PATTERN = '#^https?://(www\.)?instagram\.[A-Za-z]{2,3}/[A-Za-z0-9\-_]{5,}/?$#i';

    public function getDescription(): string
    {
        return 'Allow dots in Instagram usernames (instagram_profile profileUrlPattern)';
    }

    /*
     * The pattern is bound as a parameter instead of being written as an SQL
     * string literal: MySQL/MariaDB treat backslashes inside literals as escape
     * characters (default sql_mode) while PostgreSQL keeps them verbatim, so a
     * literal would store a different, looser regex depending on the platform.
     */
    public function up(Schema $schema): void
    {
        $this->addSql(
            'UPDATE network SET profile_url_pattern = ? WHERE identifier = ?',
            [self::NEW_PATTERN, 'instagram_profile'],
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql(
            'UPDATE network SET profile_url_pattern = ? WHERE identifier = ?',
            [self::OLD_PATTERN, 'instagram_profile'],
        );
    }
}
