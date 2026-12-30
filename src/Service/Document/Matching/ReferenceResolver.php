<?php

declare(strict_types=1);

namespace App\Service\Document\Matching;

use App\Entity\User;
use App\Repository\AccessRequestRepository;

/**
 * Normalized reference lookup over the user's reference index
 * (externalId, alternativeReferences, complaint.externalId + history).
 * Shared by AccessRequestMatcher (match level 1) and the agent tool
 * search_user_requests, so both see the same equivalences.
 */
final class ReferenceResolver
{
    public function __construct(
        private readonly AccessRequestRepository $accessRequestRepository,
        private readonly ReferenceNormalizer $normalizer,
    ) {
    }

    /**
     * @param list<string|null> $references
     * @return array{ids: list<string>, reference: ?string, field: ?string, label: ?string}
     *         ids = every request matching (0 none, 1 unique, >1 ambiguous)
     */
    public function resolve(User $user, array $references): array
    {
        $wanted = $this->normalizer->normalizeAll($references);
        if ($wanted === []) {
            return ['ids' => [], 'reference' => null, 'field' => null, 'label' => null];
        }

        $hits = [];
        $first = ['reference' => null, 'field' => null, 'label' => null];
        foreach ($this->accessRequestRepository->findReferenceIndexForUser($user) as $row) {
            foreach ($row['refs'] as [$field, $raw]) {
                $own = $this->normalizer->normalize($raw);
                if ($own === null) {
                    continue;
                }
                foreach ($wanted as $ref) {
                    if ($ref->matches($own)) {
                        $hits[$row['id']] = true;
                        if ($first['reference'] === null) {
                            $first = ['reference' => $ref->raw, 'field' => $field, 'label' => $own->label()];
                        }
                        continue 3;
                    }
                }
            }
        }

        return ['ids' => array_map('strval', array_keys($hits))] + $first;
    }
}
