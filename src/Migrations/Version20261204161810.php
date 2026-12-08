<?php

declare(strict_types=1);

namespace MatchBot\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261204161810 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Set STATS_AUTO_RECALC=0 on Campaign and Donation tables';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE Campaign STATS_AUTO_RECALC=0');
        $this->addSql('ALTER TABLE Donation STATS_AUTO_RECALC=0');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE Campaign STATS_AUTO_RECALC=DEFAULT');
        $this->addSql('ALTER TABLE Donation STATS_AUTO_RECALC=DEFAULT');
    }
}
