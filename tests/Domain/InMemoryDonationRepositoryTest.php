<?php

declare(strict_types=1);

namespace MatchBot\Tests\Domain;

use MatchBot\Domain\CampaignFunding;
use MatchBot\Domain\Fund;
use MatchBot\Domain\FundingWithdrawal;
use MatchBot\Domain\FundType;
use MatchBot\Tests\TestCase;

class InMemoryDonationRepositoryTest extends TestCase
{
    public function testFindLatestMatchedDonationWithFundingWithdrawal(): void
    {
        $repo = new InMemoryDonationRepository();

        $fund = new Fund('GBP', 'Pledge Fund', null, null, FundType::Pledge);
        $campaignFunding = new CampaignFunding($fund, '100.00', '100.00');
        $campaignFunding->setId(53520);

        $otherFunding = new CampaignFunding($fund, '100.00', '100.00');
        $otherFunding->setId(53521);

        // Donation 1: pending (not successful) with withdrawal on 53520
        $donation1 = TestCase::someDonation(amount: '20.00', collected: false);
        $fw1 = new FundingWithdrawal($campaignFunding, $donation1, '20.00');
        $donation1->addFundingWithdrawal($fw1);
        $repo->store($donation1);

        // Donation 2: collected, withdrawal on 53520 of £10
        $donation2 = TestCase::someDonation(amount: '10.00', collected: true);
        $fw2 = new FundingWithdrawal($campaignFunding, $donation2, '10.00');
        $donation2->addFundingWithdrawal($fw2);
        $repo->store($donation2);

        // Donation 3: collected, withdrawal on 53520 of £30
        $donation3 = TestCase::someDonation(amount: '30.00', collected: true);
        $fw3 = new FundingWithdrawal($campaignFunding, $donation3, '30.00');
        $donation3->addFundingWithdrawal($fw3);
        $repo->store($donation3);

        // Donation 4: collected, withdrawal on other funding
        $donation4 = TestCase::someDonation(amount: '50.00', collected: true);
        $fw4 = new FundingWithdrawal($otherFunding, $donation4, '50.00');
        $donation4->addFundingWithdrawal($fw4);
        $repo->store($donation4);

        $candidate = $repo->findLatestMatchedDonationWithFundingWithdrawal($campaignFunding);

        $this->assertNotNull($candidate);
        $this->assertSame($donation3->getUuid()->toString(), $candidate->getUuid()->toString());

        // Test when no donation exists for a funding
        $unusedFunding = new CampaignFunding($fund, '100.00', '100.00');
        $unusedFunding->setId(99999);
        $this->assertNull($repo->findLatestMatchedDonationWithFundingWithdrawal($unusedFunding));
    }
}
