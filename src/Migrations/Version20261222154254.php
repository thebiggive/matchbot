<?php

declare(strict_types=1);

namespace MatchBot\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222154254 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add column to Donation to log donation request details';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE Donation ADD refundLog JSON NOT NULL DEFAULT ('[]')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE Donation DROP refundLog');
    }
}
