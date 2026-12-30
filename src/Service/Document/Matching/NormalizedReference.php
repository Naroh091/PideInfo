<?php

declare(strict_types=1);

namespace App\Service\Document\Matching;

/**
 * Canonical form of a case/complaint reference (see ReferenceNormalizer).
 *
 *  - numbered: "NNN/YYYY" style (complaint numbers of the garantes and
 *    similar), compared by number + 4-digit year, with an optional organism
 *    prefix/suffix that only has to be compatible (absent on either side or
 *    the same organism after aliasing).
 *  - generic: any other identifier (REGAGE…, AC…, 2026/935306, E-RE-536),
 *    compared by its alphanumeric skeleton.
 */
final readonly class NormalizedReference
{
    public const KIND_NUMBERED = 'numbered';
    public const KIND_GENERIC = 'generic';

    private function __construct(
        public string $raw,
        public string $kind,
        public string $key,
        public ?string $number = null,
        public ?int $year = null,
        public ?string $organism = null,
    ) {
    }

    public static function numbered(string $raw, string $number, int $year, ?string $organism): self
    {
        return new self($raw, self::KIND_NUMBERED, $number . '/' . $year, $number, $year, $organism);
    }

    public static function generic(string $raw, string $skeleton): self
    {
        return new self($raw, self::KIND_GENERIC, $skeleton);
    }

    public function isNumbered(): bool
    {
        return $this->kind === self::KIND_NUMBERED;
    }

    public function matches(self $other): bool
    {
        if ($this->kind !== $other->kind) {
            return false;
        }
        if ($this->key !== $other->key) {
            return false;
        }
        if ($this->isNumbered()) {
            return $this->organism === null || $other->organism === null || $this->organism === $other->organism;
        }

        return true;
    }

    /** Human form for reasons/audit: "252/2026 (CTG)". */
    public function label(): string
    {
        return $this->isNumbered() && $this->organism !== null
            ? sprintf('%s (%s)', $this->key, $this->organism)
            : $this->key;
    }
}
