<?php

declare(strict_types=1);

namespace App\Tests\Service\Document\Matching;

use App\Service\Document\Matching\ReferenceExtractor;
use PHPUnit\Framework\TestCase;

final class ReferenceExtractorTest extends TestCase
{
    public function testComplaintPhaseExtractsGaranteNumbersFromFilenameAndText(): void
    {
        $refs = (new ReferenceExtractor())->extract([
            'CTG 252_26.pdf',
            'Resolución de la reclamación 2112/2026 del CTBG.',
            '888_2026 CTPD',
        ], complaintPhase: true);

        self::assertContains('CTG 252_26', $refs);
        self::assertContains('2112/2026', $refs);
        self::assertContains('888_2026 CTPD', $refs);
    }

    public function testComplaintNumbersAreIgnoredOutsideComplaintPhase(): void
    {
        $refs = (new ReferenceExtractor())->extract(['CTG 252_26.pdf', 'reclamación 2112/2026'], complaintPhase: false);

        self::assertSame([], $refs);
    }

    public function testRegistryAndPortalIdsAreAlwaysExtracted(): void
    {
        $refs = (new ReferenceExtractor())->extract([
            'Justificante REGAGE26e00097580743 — Expediente nº 2026/935306',
            'Notificación AC2000000997001',
        ], complaintPhase: false);

        self::assertSame(['REGAGE26e00097580743', 'AC2000000997001', '2026/935306'], $refs);
    }

    public function testCitedResolutionsAreNotExtracted(): void
    {
        // "R/CTBG 342/2024" style citations in the body must not be signals.
        $refs = (new ReferenceExtractor())->extract(['Como ya dijo este Consejo en R/CTBG/342/2024 …', 'expediente de contratación'], complaintPhase: true);

        self::assertSame([], $refs);
    }

    public function testFullTextIsScannedOnlyInItsHead(): void
    {
        $fullText = 'Reclamación nº 915/2026' . str_repeat(' x', ReferenceExtractor::FULL_TEXT_HEAD) . ' CTBG 1/2020';
        $texts = ReferenceExtractor::textsFor([], 'doc.pdf', $fullText);
        $refs = (new ReferenceExtractor())->extract($texts, complaintPhase: true);

        self::assertSame(['915/2026'], $refs);
    }
}
