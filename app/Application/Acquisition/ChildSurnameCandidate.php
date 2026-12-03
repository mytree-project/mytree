<?php

declare(strict_types=1);

namespace App\Application\Acquisition;

use App\Domain\Acquisition\ClaimDerivation;
use App\Domain\Acquisition\DerivedClaimProposal;
use App\Domain\Acquisition\MentionId;
use App\Domain\Acquisition\PredicateKey;
use App\Domain\Acquisition\PredicateVocabulary;
use App\Domain\Acquisition\TextClaimValue;

final readonly class ChildSurnameCandidate
{
    public function __construct(
        public MentionId $child,
        public TextClaimValue $surname,
        public ClaimDerivation $derivation,
    ) {}

    public function matches(DerivedClaimProposal $proposal): bool
    {
        return $proposal->subjectMentionId->value === $this->child->value
            && $proposal->predicate->key === PredicateKey::PersonSurname
            && $proposal->predicate->schemaVersion === PredicateVocabulary::INITIAL_SCHEMA_VERSION
            && $proposal->objectMentionId === null
            && $proposal->qualifiers->isEmpty()
            && $proposal->value instanceof TextClaimValue
            && $proposal->value->rawValue === $this->surname->rawValue
            && $proposal->value->schemaVersion() === $this->surname->schemaVersion()
            && $proposal->derivation->serialize() === $this->derivation->serialize();
    }
}
