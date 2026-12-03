<?php

declare(strict_types=1);

namespace App\Application\Acquisition;

use App\Application\Settings\Acquisition\DerivedClaimRuleRegistry;
use App\Domain\Acquisition\ClaimDerivation;
use App\Domain\Acquisition\ClaimOriginKind;
use App\Domain\Acquisition\ClaimRevision;
use App\Domain\Acquisition\ClaimRevisionId;
use App\Domain\Acquisition\DerivedClaimProposal;
use App\Domain\Acquisition\EnumClaimValue;
use App\Domain\Acquisition\EventTypeClaimValueKey;
use App\Domain\Acquisition\MentionId;
use App\Domain\Acquisition\MentionRevisionId;
use App\Domain\Acquisition\PredicateKey;
use App\Domain\Acquisition\SourceId;
use App\Domain\Acquisition\TextClaimValue;

/**
 * Read-only, deterministic candidate generation from accepted Source-local
 * Direct assertions. A missing father is a selection condition, not evidence
 * about legitimacy, paternity, or a historical naming convention.
 */
final readonly class ChildSurnameCandidateGenerator
{
    public const RULE_VERSION = '1';

    public const IMPLEMENTATION_SIGNATURE = 'explicit-birth-parent-surname-v1';

    private const OUTPUT_PREFIX = 'child-surname:';

    /** @var list<PredicateKey> */
    private const INPUTS = [
        PredicateKey::EventType,
        PredicateKey::EventChild,
        PredicateKey::EventFather,
        PredicateKey::EventMother,
        PredicateKey::EventParent,
        PredicateKey::PersonSurname,
    ];

    public function __construct(
        private SourceRepository $sources,
        private ClaimRepository $claims,
        private ClaimRevisionRepository $claimRevisions,
        private MentionRevisionRepository $mentionRevisions,
    ) {}

    public static function manages(ClaimDerivation $derivation): bool
    {
        return $derivation->ruleId === DerivedClaimRuleRegistry::CHILD_SURNAME
            && str_starts_with($derivation->outputKey, self::OUTPUT_PREFIX);
    }

    /** @return list<ChildSurnameCandidate> */
    public function forSource(SourceId $sourceId): array
    {
        $source = $this->sources->find($sourceId);
        if ($source === null || $source->type->key !== 'civil.birth' || $source->type->schemaVersion !== 1) {
            return [];
        }

        /** @var array<string, array<string, list<ClaimRevision>>> $events */
        $events = [];
        /** @var array<string, list<ClaimRevision>> $surnames */
        $surnames = [];
        foreach ($this->claims->forSource($sourceId) as $claim) {
            if ($claim->origin->kind === ClaimOriginKind::Derived
                || ! in_array($claim->predicate->key, self::INPUTS, true)) {
                continue;
            }

            $revision = $this->claimRevisions->latestForClaim($sourceId, $claim->id)
                ?? throw EvidenceStateCaptureIncomplete::missingClaimRevision($claim->id);
            $subjectId = $claim->subjectMentionId->value;
            if ($claim->predicate->key === PredicateKey::PersonSurname) {
                $surnames[$subjectId][] = $revision;
            } else {
                $events[$subjectId][$claim->predicate->key->value][] = $revision;
            }
        }

        /** @var array<string, int> $birthContexts */
        $birthContexts = [];
        /** @var list<ChildSurnameCandidate> $candidates */
        $candidates = [];
        ksort($events, SORT_STRING);
        foreach ($events as $eventId => $event) {
            $types = $event[PredicateKey::EventType->value] ?? [];
            if (! $this->isBirth($types)) {
                continue;
            }

            $children = $this->rolesByPerson($event[PredicateKey::EventChild->value] ?? []);
            if ($children === null) {
                continue;
            }
            foreach (array_keys($children) as $childId) {
                $birthContexts[$childId] = ($birthContexts[$childId] ?? 0) + 1;
            }

            $fathers = $this->rolesByPerson($event[PredicateKey::EventFather->value] ?? []);
            $mothers = $this->rolesByPerson($event[PredicateKey::EventMother->value] ?? []);
            $genericParents = $this->rolesByPerson($event[PredicateKey::EventParent->value] ?? []);
            if ($fathers === null || $mothers === null || $genericParents === null
                || count($fathers) > 1 || count($mothers) > 1
                || array_intersect_key($fathers, $mothers) !== []) {
                continue;
            }

            $parents = $fathers + $mothers;
            // An unclassified parent may be the father; never manufacture
            // maternal fallback or choose arbitrarily among ambiguous roles.
            if (array_diff_key($genericParents, $parents) !== []) {
                continue;
            }
            $parentId = array_key_first($fathers) ?? array_key_first($mothers);
            if ($parentId === null || isset($children[$parentId])
                || array_intersect_key($children, $parents) !== []) {
                continue;
            }

            $parentSurnames = $surnames[$parentId] ?? [];
            $surname = $this->unambiguousSurname($parentSurnames);
            if ($surname === null) {
                continue; // A listed father without a usable surname never falls back to the mother.
            }

            $parentRoots = $types;
            foreach ([$fathers, $mothers, $genericParents] as $roles) {
                foreach ($roles as $revisions) {
                    $parentRoots = [...$parentRoots, ...$revisions];
                }
            }

            foreach ($children as $childId => $childRoots) {
                // Text values cannot establish a semantic contradiction merely
                // from spelling differences. Direct child surnames take precedence.
                if (isset($surnames[$childId])) {
                    continue;
                }

                $mentionIds = [$eventId, $childId, ...array_keys($parents)];
                $mentionRoots = $this->mentionRoots($sourceId, $mentionIds);
                if ($mentionRoots === null) {
                    continue;
                }

                $roots = [...$parentRoots, ...$childRoots, ...$parentSurnames];
                $candidates[] = new ChildSurnameCandidate(
                    child: new MentionId($childId),
                    surname: $surname,
                    derivation: new ClaimDerivation(
                        ruleId: DerivedClaimRuleRegistry::CHILD_SURNAME,
                        ruleVersion: self::RULE_VERSION,
                        implementationSignature: self::IMPLEMENTATION_SIGNATURE,
                        outputKey: self::OUTPUT_PREFIX.$childId,
                        inputClaimRevisionIds: array_map(
                            static fn (ClaimRevision $revision): ClaimRevisionId => $revision->id,
                            $roots,
                        ),
                        inputMentionRevisionIds: $mentionRoots,
                        assumptions: [
                            'source_type' => 'civil.birth',
                            'source_type_schema_version' => 1,
                            'parent_selection' => $fathers === [] ? 'mother_when_father_not_listed' : 'father',
                            'conditional_name_inference' => true,
                            'requires_review' => true,
                        ],
                    ),
                );
            }
        }

        // Do not choose one of several independently asserted birth contexts
        // for the same child merely by repository or insertion order.
        $eligible = array_values(array_filter(
            $candidates,
            static fn (ChildSurnameCandidate $candidate): bool => $birthContexts[$candidate->child->value] === 1,
        ));
        usort(
            $eligible,
            static fn (ChildSurnameCandidate $left, ChildSurnameCandidate $right): int => strcmp(
                $left->child->value,
                $right->child->value,
            ),
        );

        return $eligible;
    }

    public function matches(DerivedClaimProposal $proposal): bool
    {
        foreach ($this->forSource($proposal->sourceId) as $candidate) {
            if ($candidate->matches($proposal)) {
                return true;
            }
        }

        return false;
    }

    /** @param list<ClaimRevision> $types */
    private function isBirth(array $types): bool
    {
        if ($types === []) {
            return false;
        }
        foreach ($types as $revision) {
            $claim = $revision->reconstruct()->claim;
            if (! $claim->qualifiers->isEmpty()
                || ! $claim->value instanceof EnumClaimValue
                || $claim->value->key !== EventTypeClaimValueKey::Birth->value) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<ClaimRevision>  $revisions
     * @return array<string, list<ClaimRevision>>|null
     */
    private function rolesByPerson(array $revisions): ?array
    {
        $roles = [];
        foreach ($revisions as $revision) {
            $claim = $revision->reconstruct()->claim;
            if ($claim->objectMentionId === null || ! $claim->qualifiers->isEmpty()) {
                return null;
            }
            $roles[$claim->objectMentionId->value][] = $revision;
        }
        ksort($roles, SORT_STRING);

        return $roles;
    }

    /** @param list<ClaimRevision> $revisions */
    private function unambiguousSurname(array $revisions): ?TextClaimValue
    {
        $surname = null;
        foreach ($revisions as $revision) {
            $claim = $revision->reconstruct()->claim;
            $value = $claim->value;
            if (! $value instanceof TextClaimValue || ! $claim->qualifiers->isEmpty()
                || ($surname !== null && $surname->rawValue !== $value->rawValue)) {
                return null;
            }
            $surname = $value;
        }

        return $surname;
    }

    /**
     * @param  list<string>  $mentionIds
     * @return list<MentionRevisionId>|null
     */
    private function mentionRoots(SourceId $sourceId, array $mentionIds): ?array
    {
        $roots = [];
        foreach (array_unique($mentionIds) as $mentionId) {
            $revision = $this->mentionRevisions->latestForMention($sourceId, new MentionId($mentionId));
            if ($revision === null) {
                return null;
            }
            $roots[] = $revision->id;
        }

        return $roots;
    }
}
