<?php

declare(strict_types=1);

namespace MatchBot\Application\Matching;

use Doctrine\ORM\EntityManagerInterface;
use MatchBot\Application\Messenger\DonationUpserted;
use MatchBot\Application\RealTimeMatchingStorage;
use MatchBot\Domain\CampaignFunding;
use MatchBot\Domain\CampaignFundingRepository;
use MatchBot\Domain\Donation;
use MatchBot\Domain\DonationRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\RoutableMessageBus;

class OvermatchedFundsPatcher
{
    /**
     * Map of default known discrepancy amounts per affected CampaignFunding ID.
     * Note: 55767 had 3 unpersisted donation attempts, so its total is the sum.
     * These can be overridden via CLI options at runtime.
     *
     * @var array<int, numeric-string>
     */
    public const array DEFAULT_FUNDING_DISCREPANCIES = [
        53520 => '25.00',
        57503 => '25.00',
        58320 => '20.00',
        55767 => '115.00', // over 3 donations
        52015 => '100.00',
        58419 => '20.00',
        51611 => '10.00',
        51400 => '5.00',
    ];

    public function __construct(
        private CampaignFundingRepository $campaignFundingRepository,
        private DonationRepository $donationRepository,
        private Allocator $allocator,
        private Adapter $matchingAdapter,
        private EntityManagerInterface $entityManager,
        private RealTimeMatchingStorage $matchingStorage,
        private LoggerInterface $logger,
        private RoutableMessageBus $bus,
    ) {
    }

    public function getRedisFlagKey(int $fundingId): string
    {
        return sprintf('patch-mat-509-funding-%d-applied', $fundingId);
    }

    public function isAlreadyApplied(int $fundingId): bool
    {
        return $this->matchingStorage->get($this->getRedisFlagKey($fundingId)) === '1';
    }

    public function markApplied(int $fundingId): void
    {
        $this->matchingStorage->set($this->getRedisFlagKey($fundingId), '1', []);
    }

    /**
     * Inspects a CampaignFunding and returns structured audit data for dry-run/preview.
     *
     * @param numeric-string $discrepancy
     * @return array{
     *     fundingId: int,
     *     currency: string,
     *     dbAmountAvailable: string,
     *     redisAmountAvailable: string,
     *     discrepancy: string,
     *     alreadyApplied: bool,
     *     candidateDonation: ?array{
     *         uuid: string,
     *         amount: string,
     *         status: string,
     *         matchedTotal: string,
     *         withdrawalOnTarget: string,
     *         withdrawals: list<array{fundingId: int, amount: string}>
     *     },
     *     siblingFundings: list<array{
     *         id: int,
     *         fundName: string,
     *         fundType: string,
     *         dbAmountAvailable: string,
     *         redisAmountAvailable: string
     *     }>,
     *     totalSiblingAvailable: string,
     *     canPatch: bool,
     *     strategy: 'redistribute'|'direct_subtract'|'blocked'
     * }
     */
    public function inspectFunding(CampaignFunding $funding, string $discrepancy): array
    {
        $fundingId = $funding->getId();
        \assert(is_int($fundingId));

        $alreadyApplied = $this->isAlreadyApplied($fundingId);
        $redisAmountAvailable = $this->matchingAdapter->getAmountAvailable($funding);
        $dbAmountAvailable = $funding->getAmountAvailable();
        $currency = $funding->getCurrencyCode();

        $candidate = $this->donationRepository->findLatestMatchedDonationWithFundingWithdrawal($funding);

        $candidateData = null;
        $siblingFundingsData = [];
        $totalSiblingAvailable = '0.00';

        if ($candidate !== null) {
            $withdrawalsData = [];
            $withdrawalOnTarget = '0.00';
            foreach ($candidate->getFundingWithdrawals() as $fw) {
                $cfId = $fw->getCampaignFunding()->getId();
                \assert(is_int($cfId));
                $withdrawalsData[] = [
                    'fundingId' => $cfId,
                    'amount' => $fw->getAmount(),
                ];
                if ($cfId === $fundingId) {
                    $withdrawalOnTarget = bcadd($withdrawalOnTarget, $fw->getAmount(), 2);
                }
            }

            $candidateData = [
                'uuid' => $candidate->getUuid()->toString(),
                'amount' => $candidate->getAmount(),
                'status' => $candidate->getDonationStatus()->value,
                'matchedTotal' => $candidate->getFundingWithdrawalTotal(),
                'withdrawalOnTarget' => $withdrawalOnTarget,
                'withdrawals' => $withdrawalsData,
            ];

            // Get sibling fundings on candidate's campaign
            $campaign = $candidate->getCampaign();
            $allFundings = $this->campaignFundingRepository->getAllFundingsForCampaign($campaign);
            foreach ($allFundings as $cf) {
                if ($cf->getId() === $fundingId) {
                    continue;
                }

                $cfRedisAvailable = $this->matchingAdapter->getAmountAvailable($cf);
                $siblingFundingsData[] = [
                    'id' => $cf->getId() ?? 0,
                    'fundName' => $cf->getFund()->getName(),
                    'fundType' => $cf->getFund()->getFundType()->value,
                    'dbAmountAvailable' => $cf->getAmountAvailable(),
                    'redisAmountAvailable' => $cfRedisAvailable,
                ];

                if (bccomp($cfRedisAvailable, '0.00', 2) > 0) {
                    $totalSiblingAvailable = bcadd($totalSiblingAvailable, $cfRedisAvailable, 2);
                }
            }
        }

        $strategy = 'blocked';
        $canPatch = false;

        if ($candidate !== null) {
            $strategy = 'redistribute';
            $canPatch = true;
        } elseif (bccomp($redisAmountAvailable, $discrepancy, 2) >= 0) {
            $strategy = 'direct_subtract';
            $canPatch = true;
        }

        return [
            'fundingId' => $fundingId,
            'currency' => $currency,
            'dbAmountAvailable' => $dbAmountAvailable,
            'redisAmountAvailable' => $redisAmountAvailable,
            'discrepancy' => $discrepancy,
            'alreadyApplied' => $alreadyApplied,
            'candidateDonation' => $candidateData,
            'siblingFundings' => $siblingFundingsData,
            'totalSiblingAvailable' => $totalSiblingAvailable,
            'canPatch' => $canPatch,
            'strategy' => $strategy,
        ];
    }

    /**
     * Executes the patch on a single CampaignFunding.
     *
     * @param numeric-string $discrepancy
     * @return array{
     *     fundingId: int,
     *     status: 'already_applied'|'success'|'failed',
     *     strategy: 'redistribute'|'direct_subtract'|'none',
     *     message: string,
     *     newAvailableBalance?: string,
     *     candidateDonationUuid?: string,
     *     amountMatchedAfter?: string
     * }
     */
    public function patchFunding(CampaignFunding $funding, string $discrepancy): array
    {
        $fundingId = $funding->getId();
        \assert(is_int($fundingId));

        if ($this->isAlreadyApplied($fundingId)) {
            $message = sprintf('CampaignFunding ID %d has already been patched.', $fundingId);
            $this->logger->info($message);
            return [
                'fundingId' => $fundingId,
                'status' => 'already_applied',
                'strategy' => 'none',
                'message' => $message,
            ];
        }

        $candidate = $this->donationRepository->findLatestMatchedDonationWithFundingWithdrawal($funding);

        if ($candidate !== null) {
            $matchedBefore = $candidate->getFundingWithdrawalTotal();
            $candidateUuid = $candidate->getUuid()->toString();

            $this->logger->info(sprintf(
                'Patching CampaignFunding %d by redistributing candidate donation %s (matched £%s). Deducting discrepancy £%s',
                $fundingId,
                $candidateUuid,
                $matchedBefore,
                $discrepancy
            ));

            // 1. Release match funds on candidate donation
            /** @psalm-suppress InternalMethod */
            $this->allocator->releaseMatchFunds($candidate);

            // 2. Subtract discrepancy from target funding
            $newTargetBalance = $this->matchingAdapter->subtractAmount(
                funding: $funding,
                amount: $discrepancy,
                donationId: null,
                extraComment: sprintf('MAT-509 patch deduction of £%s', $discrepancy)
            );

            // 3. Flush changes to DB
            $this->entityManager->flush();

            // 4. Refresh ORM entities
            $fundingsToRefresh = $this->campaignFundingRepository->getAllFundingsForCampaign($candidate->getCampaign());
            if ($fundingsToRefresh === []) {
                $fundingsToRefresh = [$funding];
            }
            foreach ($fundingsToRefresh as $cf) {
                $this->entityManager->refresh($cf);
            }

            // 5. Reallocate match funds
            $amountNewlyMatched = $this->allocator->allocateMatchFunds($candidate);

            if (bccomp($amountNewlyMatched, $matchedBefore, 2) === -1) {
                $this->logger->warning(sprintf(
                    'Donation %s match funds reduced from £%s to £%s after MAT-509 reallocation for funding ID %d',
                    $candidateUuid,
                    $matchedBefore,
                    $amountNewlyMatched,
                    $fundingId
                ));
            }

            // 6. Flush DB and dispatch event
            $this->entityManager->flush();
            $this->bus->dispatch(DonationUpserted::fromDonationEnveloped($candidate));

            // 7. Mark as completed in Redis
            $this->markApplied($fundingId);

            $message = sprintf(
                'Successfully patched CampaignFunding ID %d via candidate donation %s. Target new balance: £%s, candidate re-matched: £%s (was £%s).',
                $fundingId,
                $candidateUuid,
                $newTargetBalance,
                $amountNewlyMatched,
                $matchedBefore
            );
            $this->logger->info($message);

            return [
                'fundingId' => $fundingId,
                'status' => 'success',
                'strategy' => 'redistribute',
                'message' => $message,
                'newAvailableBalance' => $newTargetBalance,
                'candidateDonationUuid' => $candidateUuid,
                'amountMatchedAfter' => $amountNewlyMatched,
            ];
        }

        // Fallback: direct subtraction if sufficient balance exists
        $currentRedis = $this->matchingAdapter->getAmountAvailable($funding);
        if (bccomp($currentRedis, $discrepancy, 2) < 0) {
            $message = sprintf(
                'Cannot patch CampaignFunding ID %d: no candidate donation found and available balance (£%s) is less than discrepancy (£%s).',
                $fundingId,
                $currentRedis,
                $discrepancy
            );
            $this->logger->error($message);
            return [
                'fundingId' => $fundingId,
                'status' => 'failed',
                'strategy' => 'direct_subtract',
                'message' => $message,
            ];
        }

        $newBalance = $this->matchingAdapter->subtractAmount(
            funding: $funding,
            amount: $discrepancy,
            donationId: null,
            extraComment: sprintf('MAT-509 patch direct balance deduction of £%s', $discrepancy)
        );

        $this->entityManager->flush();
        $this->markApplied($fundingId);

        $message = sprintf(
            'Successfully patched CampaignFunding ID %d via direct subtraction. Subtracted £%s, new available balance: £%s.',
            $fundingId,
            $discrepancy,
            $newBalance
        );
        $this->logger->info($message);

        return [
            'fundingId' => $fundingId,
            'status' => 'success',
            'strategy' => 'direct_subtract',
            'message' => $message,
            'newAvailableBalance' => $newBalance,
        ];
    }
}
