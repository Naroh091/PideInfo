<?php

declare(strict_types=1);

namespace App\Service\Document\Matching;

use App\Entity\AccessRequest;
use App\Entity\Document;

/**
 * Outcome of AccessRequestMatcher::decide() for a document (or a batch).
 *
 * Levels (docs/document-processing.md, "Match"):
 *  - reference  → unique normalized reference match. Link, no modal (MATCH_REFERENCE).
 *  - agentic    → matchedRequestId from the agent, owned and phase-compatible. Link, no modal (MATCH_REFERENCE).
 *  - semantic   → content score ≥ HIGH with margin. Link, no modal (MATCH_SEMANTIC).
 *  - suggested  → best candidate in [LOW, HIGH) with margin. Provisional link,
 *                 verification modal (MATCH_KEYWORDS = "pending confirmation").
 *  - ambiguous  → several references match, or candidates tie. NO link; the
 *                 orphan modal shows the candidates first.
 *  - none       → nothing above LOW. Orphan (or auto-create for Request/Receipt).
 */
final class MatchDecision
{
    public const LEVEL_REFERENCE = 'reference';
    public const LEVEL_AGENTIC = 'agentic';
    public const LEVEL_SEMANTIC = 'semantic';
    public const LEVEL_SUGGESTED = 'suggested';
    public const LEVEL_AMBIGUOUS = 'ambiguous';
    public const LEVEL_NONE = 'none';

    /** Max candidates persisted for the modal. */
    public const MAX_CANDIDATES = 5;

    /** @var array<string, mixed> */
    private array $extra = [];

    /**
     * @param list<MatchCandidate> $candidates ordered, best first
     * @param list<string>         $reasons
     */
    public function __construct(
        public readonly string $level,
        public readonly ?AccessRequest $request = null,
        public readonly ?float $score = null,
        public readonly array $reasons = [],
        public readonly array $candidates = [],
        public readonly ?string $reference = null,
    ) {
    }

    public static function none(array $candidates = []): self
    {
        return new self(self::LEVEL_NONE, candidates: $candidates);
    }

    /** Document::MATCH_* to store, null when the document is not linked. */
    public function matchMethod(): ?string
    {
        return match ($this->level) {
            self::LEVEL_REFERENCE, self::LEVEL_AGENTIC => Document::MATCH_REFERENCE,
            self::LEVEL_SEMANTIC => Document::MATCH_SEMANTIC,
            self::LEVEL_SUGGESTED => Document::MATCH_KEYWORDS,
            default => null,
        };
    }

    public function links(): bool
    {
        return $this->request !== null && $this->matchMethod() !== null;
    }

    /** Certain links (no user confirmation pending): safe to feed back the complaint reference. */
    public function isCertain(): bool
    {
        return \in_array($this->level, [self::LEVEL_REFERENCE, self::LEVEL_AGENTIC, self::LEVEL_SEMANTIC], true);
    }

    public function extra(string $key): mixed
    {
        return $this->extra[$key] ?? null;
    }

    public function withExtra(string $key, mixed $value): self
    {
        $this->extra[$key] = $value;

        return $this;
    }

    /**
     * Audit stored in Document.aiMetadata['matching'] (read by the modal JSON
     * and by app:rematch-orphaned-documents).
     *
     * @return array<string, mixed>
     */
    public function toAudit(): array
    {
        return [
            'level' => $this->level,
            'method' => $this->matchMethod(),
            'requestId' => $this->request ? (string) $this->request->getId() : null,
            'score' => $this->score !== null ? round($this->score, 2) : null,
            'reasons' => $this->reasons,
            'reference' => $this->reference,
            'candidates' => array_map(
                static fn (MatchCandidate $c) => $c->toArray(),
                \array_slice($this->candidates, 0, self::MAX_CANDIDATES),
            ),
            'decidedAt' => (new \DateTimeImmutable())->format(\DATE_ATOM),
        ] + $this->extra;
    }
}
