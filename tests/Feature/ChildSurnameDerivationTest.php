<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Acquisition\ApproveDerivedClaimProposal;
use App\Application\Acquisition\CaptureEvidenceStateForSource;
use App\Application\Acquisition\ClaimRepository;
use App\Application\Acquisition\CreateClaim;
use App\Application\Acquisition\CreateMention;
use App\Application\Acquisition\CreateSource;
use App\Application\Acquisition\DerivedClaimProposalRepository;
use App\Application\Acquisition\GetEvidenceState;
use App\Application\Acquisition\RejectDerivedClaimProposal;
use App\Application\Acquisition\UpdateClaim;
use App\Application\Settings\Acquisition\DerivedClaimRulePolicies;
use App\Application\Settings\Acquisition\DerivedClaimRuleRegistry;
use App\Domain\Acquisition\Claim;
use App\Domain\Acquisition\ClaimOriginKind;
use App\Domain\Acquisition\DerivedClaimProposal;
use App\Domain\Acquisition\DerivedClaimReviewStatus;
use App\Domain\Acquisition\EnumClaimValue;
use App\Domain\Acquisition\EventTypeClaimValueKey;
use App\Domain\Acquisition\Mention;
use App\Domain\Acquisition\MentionKind;
use App\Domain\Acquisition\PredicateKey;
use App\Domain\Acquisition\PredicateVocabulary;
use App\Domain\Acquisition\Source;
use App\Domain\Acquisition\SourceType;
use App\Domain\Acquisition\TextClaimValue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

final class ChildSurnameDerivationTest extends TestCase
{
    use RefreshDatabase;

    public function test_paternal_surname_is_pending_until_attributed_approval_and_replay_is_idempotent(): void
    {
        [$source, $event, $child, $father, $mother] = $this->birth();
        $this->role($source, $event, $father, PredicateKey::EventFather);
        $this->role($source, $event, $mother, PredicateKey::EventMother);
        $this->surname($source, $father, 'Kowalski');
        $this->surname($source, $mother, 'Nowak');

        $state = app(CaptureEvidenceStateForSource::class)->capture($source->id);
        self::assertCount(6, $state->snapshot->claimRevisionIds);
        self::assertSame([], $this->derived($source));
        $proposal = $this->proposals($source)[0];
        self::assertSame(DerivedClaimReviewStatus::Pending, $proposal->status);
        self::assertSame('Kowalski', $proposal->value?->raw());
        self::assertCount(5, $proposal->derivation->inputClaimRevisionIds);
        self::assertCount(4, $proposal->derivation->inputMentionRevisionIds);

        app(CaptureEvidenceStateForSource::class)->capture($source->id);
        self::assertCount(1, $this->proposals($source));
        $approved = app(ApproveDerivedClaimProposal::class)->handle($source->id, $proposal->id, 'human:42');
        self::assertCount(7, $approved->snapshot->claimRevisionIds);
        self::assertSame('Kowalski', $this->derived($source)[0]->value?->raw());
        self::assertSame($child->id->value, $this->derived($source)[0]->subjectMentionId->value);
        self::assertCount(6, app(GetEvidenceState::class)->get($state->id)->claimRevisions);
    }

    public function test_maternal_fallback_requires_absence_of_father_and_unambiguous_surname(): void
    {
        [$source, $event, , , $mother] = $this->birth();
        $this->role($source, $event, $mother, PredicateKey::EventMother);
        $this->surname($source, $mother, 'Nowak');
        app(CaptureEvidenceStateForSource::class)->capture($source->id);

        self::assertCount(1, $this->proposals($source));
        $proposal = $this->proposals($source)[0];
        self::assertSame('Nowak', $proposal->value?->raw());
        self::assertSame('mother_when_father_not_listed', $proposal->derivation->assumptions['parent_selection']);

        $this->surname($source, $mother, 'Kowalska');
        app(CaptureEvidenceStateForSource::class)->capture($source->id);
        self::assertSame(DerivedClaimReviewStatus::Invalidated, $this->proposals($source)[0]->status);
        self::assertSame([], $this->derived($source));
    }

    public function test_listed_father_without_surname_never_triggers_maternal_fallback(): void
    {
        [$source, $event, , $father, $mother] = $this->birth();
        $this->role($source, $event, $father, PredicateKey::EventFather);
        $this->role($source, $event, $mother, PredicateKey::EventMother);
        $this->surname($source, $mother, 'Nowak');

        app(CaptureEvidenceStateForSource::class)->capture($source->id);
        self::assertSame([], $this->proposals($source));
    }

    public function test_unknown_parent_role_and_baptism_are_not_birth_surname_evidence(): void
    {
        [$source, $event, , $father, $mother] = $this->birth();
        $this->role($source, $event, $father, PredicateKey::EventParent);
        $this->role($source, $event, $mother, PredicateKey::EventMother);
        $this->surname($source, $mother, 'Nowak');
        app(CaptureEvidenceStateForSource::class)->capture($source->id);
        self::assertSame([], $this->proposals($source));

        [$baptism, $event, , $father] = $this->birth(EventTypeClaimValueKey::Baptism);
        $this->role($baptism, $event, $father, PredicateKey::EventFather);
        $this->surname($baptism, $father, 'Kowalski');
        app(CaptureEvidenceStateForSource::class)->capture($baptism->id);
        self::assertSame([], $this->proposals($baptism));
    }

    public function test_added_father_invalidates_old_fallback_even_before_recapture(): void
    {
        [$source, $event, , $father, $mother] = $this->birth();
        $this->role($source, $event, $mother, PredicateKey::EventMother);
        $this->surname($source, $mother, 'Nowak');
        app(CaptureEvidenceStateForSource::class)->capture($source->id);
        $old = $this->proposals($source)[0];

        $this->role($source, $event, $father, PredicateKey::EventFather);
        $this->surname($source, $father, 'Kowalski');
        $this->expectException(InvalidArgumentException::class);
        app(ApproveDerivedClaimProposal::class)->handle($source->id, $old->id, 'human');
    }

    public function test_direct_child_surnames_suppress_pending_or_accepted_outputs_without_rewriting_history(): void
    {
        [$source, $event, $child, $father] = $this->birth();
        $this->role($source, $event, $father, PredicateKey::EventFather);
        $this->surname($source, $father, 'Kowalski');
        app(DerivedClaimRulePolicies::class)->update(DerivedClaimRuleRegistry::CHILD_SURNAME, true, true, 'admin');
        $old = app(CaptureEvidenceStateForSource::class)->capture($source->id);
        self::assertCount(1, $this->derived($source));
        self::assertSame(DerivedClaimReviewStatus::Accepted, $this->proposals($source)[0]->status);

        // Different literal spelling is not proof of typed incompatibility.
        $this->surname($source, $child, 'Kowalska');
        $new = app(CaptureEvidenceStateForSource::class)->capture($source->id);
        self::assertSame([], $this->derived($source));
        self::assertSame(DerivedClaimReviewStatus::Invalidated, $this->proposals($source)[0]->status);
        self::assertCount(5, $new->snapshot->claimRevisionIds);
        self::assertCount(5, app(GetEvidenceState::class)->get($old->id)->claimRevisions);
    }

    public function test_exact_rejection_wins_over_auto_policy_then_new_input_is_auto_accepted(): void
    {
        [$source, $event, , $father] = $this->birth();
        $this->role($source, $event, $father, PredicateKey::EventFather);
        $surname = $this->surname($source, $father, 'Kowalski');
        app(CaptureEvidenceStateForSource::class)->capture($source->id);
        $proposal = $this->proposals($source)[0];
        app(RejectDerivedClaimProposal::class)->handle($source->id, $proposal->id, 'human');

        app(DerivedClaimRulePolicies::class)->update(DerivedClaimRuleRegistry::CHILD_SURNAME, true, true, 'admin');
        app(CaptureEvidenceStateForSource::class)->capture($source->id);
        self::assertSame([], $this->derived($source));
        self::assertCount(1, $this->proposals($source));

        app(UpdateClaim::class)->handle(
            sourceId: $source->id,
            claimId: $surname->id,
            subjectMentionId: $father->id,
            predicate: PredicateVocabulary::get(PredicateKey::PersonSurname),
            value: new TextClaimValue('Nowak'),
        );
        $state = app(CaptureEvidenceStateForSource::class)->capture($source->id);
        self::assertCount(5, $state->snapshot->claimRevisionIds);
        self::assertSame('Nowak', $this->derived($source)[0]->value?->raw());
        $accepted = array_values(array_filter(
            $this->proposals($source),
            static fn (DerivedClaimProposal $candidate): bool => $candidate->status === DerivedClaimReviewStatus::Accepted,
        ));
        self::assertCount(1, $accepted);
        $history = app(DerivedClaimProposalRepository::class)->history($source->id, $accepted[0]->id);
        self::assertStringStartsWith('system:rule-policy:child_surname:', $history[1]['actor']);
        self::assertSame($state->id->value, $history[1]['evidence_state_id']);
    }

    /** @return array{Source, Mention, Mention, Mention, Mention} */
    private function birth(EventTypeClaimValueKey $type = EventTypeClaimValueKey::Birth): array
    {
        $source = app(CreateSource::class)->handle(new SourceType('civil.birth'));
        $event = app(CreateMention::class)->handle($source->id, MentionKind::event(), 'event');
        $child = app(CreateMention::class)->handle($source->id, MentionKind::person(), 'child');
        $father = app(CreateMention::class)->handle($source->id, MentionKind::person(), 'person.1');
        $mother = app(CreateMention::class)->handle($source->id, MentionKind::person(), 'person.2');
        app(CreateClaim::class)->handle(
            sourceId: $source->id,
            subjectMentionId: $event->id,
            predicate: PredicateVocabulary::get(PredicateKey::EventType),
            value: new EnumClaimValue($type->value, $type->value),
        );
        $this->role($source, $event, $child, PredicateKey::EventChild);

        return [$source, $event, $child, $father, $mother];
    }

    private function role(Source $source, Mention $event, Mention $person, PredicateKey $key): void
    {
        app(CreateClaim::class)->handle(
            sourceId: $source->id,
            subjectMentionId: $event->id,
            predicate: PredicateVocabulary::get($key),
            objectMentionId: $person->id,
        );
    }

    private function surname(Source $source, Mention $person, string $surname): Claim
    {
        return app(CreateClaim::class)->handle(
            sourceId: $source->id,
            subjectMentionId: $person->id,
            predicate: PredicateVocabulary::get(PredicateKey::PersonSurname),
            value: new TextClaimValue($surname),
        );
    }

    /** @return list<Claim> */
    private function derived(Source $source): array
    {
        return array_values(array_filter(
            app(ClaimRepository::class)->forSource($source->id),
            static fn (Claim $claim): bool => $claim->origin->kind === ClaimOriginKind::Derived,
        ));
    }

    /** @return list<DerivedClaimProposal> */
    private function proposals(Source $source): array
    {
        return app(DerivedClaimProposalRepository::class)->forSource($source->id);
    }
}
