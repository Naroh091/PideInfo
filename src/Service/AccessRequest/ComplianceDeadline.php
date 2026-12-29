<?php

declare(strict_types=1);

namespace App\Service\AccessRequest;

/**
 * Plazo de cumplimiento de una resolución estimatoria de reclamación, junto
 * con su procedencia (auditoría en DeadlineHistory):
 *
 *  - SOURCE_RESOLUTION_DATE   → la resolución fija una fecha concreta.
 *  - SOURCE_RESOLUTION_PERIOD → la resolución fija un plazo (N días/meses).
 *  - SOURCE_MANUAL            → fecha indicada al registrar la estimación a
 *                               mano (MCP update_complaint_status).
 *  - SOURCE_LEGAL_DEFAULT     → no consta plazo: defecto legal
 *                               (ApplicableLaw::complianceAfterComplaintDays).
 */
final readonly class ComplianceDeadline
{
    public const SOURCE_RESOLUTION_DATE = 'resolution_date';
    public const SOURCE_RESOLUTION_PERIOD = 'resolution_period';
    public const SOURCE_MANUAL = 'manual';
    public const SOURCE_LEGAL_DEFAULT = 'legal_default';

    public function __construct(
        public \DateTimeImmutable $deadline,
        public string $source,
        public string $description,
    ) {
    }

    /** Whether the deadline comes from the resolution itself (not the legal default). */
    public function isExtractedFromResolution(): bool
    {
        return $this->source === self::SOURCE_RESOLUTION_DATE
            || $this->source === self::SOURCE_RESOLUTION_PERIOD;
    }
}
