<?php

declare(strict_types=1);

namespace App\Service\Document\Matching;

use App\Entity\AccessRequest;

/** One scored request for a document (RequestMatchScorer). */
final readonly class MatchCandidate
{
    /**
     * @param list<string> $reasons human-readable signals, Spanish, shown in the modal
     */
    public function __construct(
        public AccessRequest $request,
        public float $score,
        public array $reasons,
        public bool $compatible = true,
    ) {
    }

    /** @return array{requestId: string, score: float, reasons: list<string>} */
    public function toArray(): array
    {
        return [
            'requestId' => (string) $this->request->getId(),
            'score' => round($this->score, 2),
            'reasons' => $this->reasons,
        ];
    }
}
