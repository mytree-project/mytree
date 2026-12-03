<?php

declare(strict_types=1);

namespace App\Application\Acquisition;

use App\Domain\Acquisition\DerivedClaimReviewStatus;
use App\Domain\Acquisition\PredicateKey;
use App\Domain\Acquisition\PredicateVocabulary;
use App\Domain\Acquisition\SourceId;

/** Publish only current, approved outputs; retain the immutable review history. */
final readonly class ReconcileChildSurnameClaims
{
    public function __construct(
        private ChildSurnameCandidateGenerator $candidates,
        private GenerateDerivedClaim $generate,
        private DerivedClaimProposalRepository $proposals,
        private ClaimRepository $claims,
        private AcquisitionTransaction $transaction,
    ) {}

    public function reconcile(SourceId $sourceId): void
    {
        $this->transaction->run(function () use ($sourceId): void {
            $eligibleFingerprints = [];
            $keep = [];
            foreach ($this->candidates->forSource($sourceId) as $candidate) {
                $proposal = $this->generate->handle(
                    sourceId: $sourceId,
                    subjectMentionId: $candidate->child,
                    predicate: PredicateVocabulary::get(PredicateKey::PersonSurname),
                    derivation: $candidate->derivation,
                    value: $candidate->surname,
                );
                if ($proposal === null) {
                    continue;
                }

                $eligibleFingerprints[$proposal->fingerprint] = true;
                if ($proposal->status === DerivedClaimReviewStatus::Accepted) {
                    $keep[$candidate->derivation->outputKey] = true;
                }
            }

            // New context, Direct child surname, disabled policy or ambiguous
            // inputs can invalidate proposals even if all old roots still exist.
            foreach ($this->proposals->forSource($sourceId) as $proposal) {
                if (! ChildSurnameCandidateGenerator::manages($proposal->derivation)
                    || isset($eligibleFingerprints[$proposal->fingerprint])
                    || ! in_array($proposal->status, [
                        DerivedClaimReviewStatus::Pending,
                        DerivedClaimReviewStatus::Accepted,
                    ], true)) {
                    continue;
                }

                $this->proposals->transition(
                    $proposal,
                    DerivedClaimReviewStatus::Invalidated,
                    'system:child-surname-rule-no-longer-applicable',
                );
            }

            foreach ($this->claims->forSource($sourceId) as $claim) {
                $derivation = $claim->derivation;
                if ($derivation !== null && ChildSurnameCandidateGenerator::manages($derivation)
                    && ! isset($keep[$derivation->outputKey])) {
                    $this->claims->remove($sourceId, $claim->id);
                }
            }
        });
    }
}
