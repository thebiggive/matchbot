<?php

declare(strict_types=1);

namespace MatchBot\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261218163700 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Persist and correlate in-flight donation refund requests';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE Donation ADD refundRequestId CHAR(36) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_DONATION_REFUND_REQUEST_ID ON Donation (refundRequestId)');
        $this->addSql('ALTER TABLE Donation ADD refundRequestScope VARCHAR(10) DEFAULT NULL, ADD refundRequestedAt DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX UNIQ_DONATION_REFUND_REQUEST_ID ON Donation');
        $this->addSql('ALTER TABLE Donation DROP refundRequestId, DROP refundRequestScope, DROP refundRequestedAt');
    }
}