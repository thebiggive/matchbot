<?php

declare(strict_types=1);

namespace MatchBot\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261211140557 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Set STATS_AUTO_RECALC=0 on CampaignStatistics, Charity, FundingWithdrawal and MetaCampaign';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE CampaignStatistics STATS_AUTO_RECALC=0');
        $this->addSql('ALTER TABLE Charity STATS_AUTO_RECALC=0');
        $this->addSql('ALTER TABLE FundingWithdrawal STATS_AUTO_RECALC=0');
        $this->addSql('ALTER TABLE MetaCampaign STATS_AUTO_RECALC=0');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE CampaignStatistics STATS_AUTO_RECALC=DEFAULT');
        $this->addSql('ALTER TABLE Charity STATS_AUTO_RECALC=DEFAULT');
        $this->addSql('ALTER TABLE FundingWithdrawal STATS_AUTO_RECALC=DEFAULT');
        $this->addSql('ALTER TABLE MetaCampaign STATS_AUTO_RECALC=DEFAULT');
    }
}
