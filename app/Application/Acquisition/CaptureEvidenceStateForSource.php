<?php

declare(strict_types=1);

namespace App\Application\Acquisition;

use App\Application\Search\SearchProjectionScheduler;
use App\Domain\Acquisition\Claim;
use App\Domain\Acquisition\ClaimOriginKind;
use App\Domain\Acquisition\EvidenceState;
use App\Domain\Acquisition\EvidenceStateSnapshot;
use App\Domain\Acquisition\Mention;
use App\Domain\Acquisition\MentionRevisionId;
use App\Domain\Acquisition\SourceId;

final readonly class CaptureEvidenceStateForSource
{
    public function __construct(
        private SourceRevisionRepository $sourceRevisions,
        private MentionRepository $mentions,
        private MentionRevisionRepository $mentionRevisions,
        private ClaimRepository $claims,
        private ClaimRevisionRepository $claimRevisions,
        private ReconcileAgeAtEventBirthClaims $ageAtEventBirth,
        private ReconcileChildSurnameClaims $childSurnames,
        private ReconcileReviewedDerivedClaims $reviewedDerivedClaims,
        private EvidenceStateRepository $evidenceStates,
        private SourceIdentifierGenerator $identifiers,
        private EvidenceStateClock $clock,
        private SearchProjectionScheduler $searchProjectionScheduler,
        private DerivedClaimProposalRepository $proposals,
        private AcquisitionTransaction $transaction,
    ) {}

    public function capture(
        SourceId $sourceId,
        ?string $changeNote = null,
        ?string $changedBy = null,
    ): EvidenceState {
        return $this->transaction->run(
            fn (): EvidenceState => $this->captureWithinTransaction($sourceId, $changeNote, $changedBy),
        );
    }

    private function captureWithinTransaction(
        SourceId $sourceId,
        ?string $changeNote,
        ?string $changedBy,
    ): EvidenceState {
        $sourceRevision = $this->sourceRevisions->latestForSource($sourceId)
            ?? throw EvidenceStateCaptureIncomplete::missingSourceRevision($sourceId);

        // Recompute contextual surname candidates before generic review cleanup,
        // so an automatic replacement can retain its logical Claim identity.
        $this->childSurnames->reconcile($sourceId);

        // Detach stale human-reviewed results; pending/rejected rows are
        // never accepted Claims, and historical decisions remain intact.
        $this->reviewedDerivedClaims->reconcile($sourceId);

        // Materialize eligible automatic age-at-event conclusions before
        // selecting the coherent accepted ClaimRevision composition.
        // Reconciliation is idempotent and may retire suppressed results.
        $this->ageAtEventBirth->reconcile($sourceId);

        $mentionRevisionIds = array_map(
            function (Mention $mention) use ($sourceId): MentionRevisionId {
                $revision = $this->mentionRevisions->latestForMention($sourceId, $mention->id)
                    ?? throw EvidenceStateCaptureIncomplete::missingMentionRevision($mention->id);

                return $revision->id;
            },
            $this->mentions->forSource($sourceId),
        );

        $directRevisionIds = [];
        $derivedRevisions = [];
        foreach ($this->claims->forSource($sourceId) as $claim) {
            $revision = $this->claimRevisions->latestForClaim($sourceId, $claim->id)
                ?? throw EvidenceStateCaptureIncomplete::missingClaimRevision($claim->id);

            if ($claim->origin->kind === ClaimOriginKind::Derived) {
                $derivedRevisions[] = $revision;

                continue;
            }

            $directRevisionIds[$revision->id->value] = $revision->id;
        }

        $activeMentionRevisionIds = array_fill_keys(
            array_map(
                static fn (MentionRevisionId $id): string => $id->value,
                $mentionRevisionIds,
            ),
            true,
        );

        // A materialized Derived Claim is accepted evidence only as long as its
        // *exact* direct inputs and relevant Mention revisions are current.
        // Reconciliation/recomputation of stale rows is handled by #238.
        $claimRevisionIds = array_values($directRevisionIds);
        foreach ($derivedRevisions as $revision) {
            $derivation = $revision->reconstruct()->claim->derivation;
            if ($derivation === null) {
                continue;
            }

            foreach ($derivation->inputClaimRevisionIds as $inputId) {
                if (! isset($directRevisionIds[$inputId->value])) {
                    continue 2;
                }
            }

            foreach ($derivation->inputMentionRevisionIds as $inputId) {
                if (! isset($activeMentionRevisionIds[$inputId->value])) {
                    continue 2;
                }
            }

            $claimRevisionIds[] = $revision->id;
        }

        $evidenceState = $this->evidenceStates->append(
            id: $this->identifiers->evidenceStateId(),
            snapshot: EvidenceStateSnapshot::capture(
                sourceRevisionIds: [$sourceRevision->id],
                mentionRevisionIds: $mentionRevisionIds,
                claimRevisionIds: $claimRevisionIds,
            ),
            createdAt: $this->clock->now(),
            changeNote: $changeNote,
            changedBy: $changedBy,
        );

        // New automatic approvals share this exact immutable publication.
        // The enclosing transaction keeps decision links and snapshot atomic.
        $this->proposals->linkAutomaticAcceptances($sourceId, $evidenceState->id);

        $this->searchProjectionScheduler->sourceChanged($sourceId);

        return $evidenceState;
    }
}
