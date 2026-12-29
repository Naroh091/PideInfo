<?php

declare(strict_types=1);

namespace App\Tests\Service\AccessRequest;

use App\Service\AccessRequest\DeadlineCalculator;
use PHPUnit\Framework\TestCase;

final class DeadlineCalculatorTest extends TestCase
{
    private DeadlineCalculator $calculator;

    protected function setUp(): void
    {
        $this->calculator = new DeadlineCalculator();
    }

    public function testHearingDeadlineCalendarDays(): void
    {
        // Notificado el lunes 2026-06-01, 10 días naturales: cuenta del 2 al 11.
        $end = $this->calculator->calculateHearingDeadline(
            new \DateTimeImmutable('2026-06-01'), 10, 'calendar',
        );

        $this->assertSame('2026-06-11', $end->format('Y-m-d'));
    }

    public function testHearingDeadlineBusinessDaysSkipsWeekends(): void
    {
        // Notificado el viernes 2026-06-05, 10 días hábiles.
        // Cuenta desde el lunes 8: 8-12 (5) + 15-19 (10) → 2026-06-19.
        $end = $this->calculator->calculateHearingDeadline(
            new \DateTimeImmutable('2026-06-05'), 10, 'business',
        );

        $this->assertSame('2026-06-19', $end->format('Y-m-d'));
    }

    public function testHearingDeadlineBusinessDaysSkipsNationalHolidays(): void
    {
        // Notificado el viernes 2026-12-04, 3 días hábiles.
        // Sábado 5 y domingo 6 fuera; lunes 7 cuenta (1); martes 8 festivo
        // (Inmaculada); miércoles 9 (2); jueves 10 (3) → 2026-12-10.
        $end = $this->calculator->calculateHearingDeadline(
            new \DateTimeImmutable('2026-12-04'), 3, 'business',
        );

        $this->assertSame('2026-12-10', $end->format('Y-m-d'));
    }

    public function testHearingDeadlineUnknownTypeFallsBackToBusiness(): void
    {
        $business = $this->calculator->calculateHearingDeadline(
            new \DateTimeImmutable('2026-06-05'), 10, 'business',
        );
        $unknown = $this->calculator->calculateHearingDeadline(
            new \DateTimeImmutable('2026-06-05'), 10, 'lo-que-sea',
        );

        $this->assertSame($business->format('Y-m-d'), $unknown->format('Y-m-d'));
    }

    // ── Plazo de cumplimiento tras reclamación estimada ──

    private function law(int $complianceDays = 10): \App\Entity\ApplicableLaw
    {
        $law = new \App\Entity\ApplicableLaw();
        $law->setComplianceAfterComplaintDays($complianceDays);

        return $law;
    }

    public function testComplianceExplicitDateWinsOverPeriodAndDefault(): void
    {
        $result = $this->calculator->calculateComplianceDeadline(
            new \DateTimeImmutable('2026-06-01'), $this->law(),
            new \DateTimeImmutable('2026-07-31'), 15, 'business_days',
        );

        $this->assertSame('2026-07-31', $result->deadline->format('Y-m-d'));
        $this->assertSame(\App\Service\AccessRequest\ComplianceDeadline::SOURCE_RESOLUTION_DATE, $result->source);
        $this->assertTrue($result->isExtractedFromResolution());
    }

    public function testCompliancePeriodInBusinessDays(): void
    {
        // Lunes 2026-06-01 + 15 hábiles: 2-5 (4), 8-12 (9), 15-19 (14), 22 (15).
        $result = $this->calculator->calculateComplianceDeadline(
            new \DateTimeImmutable('2026-06-01'), $this->law(), null, 15, 'business_days',
        );

        $this->assertSame('2026-06-22', $result->deadline->format('Y-m-d'));
        $this->assertSame(\App\Service\AccessRequest\ComplianceDeadline::SOURCE_RESOLUTION_PERIOD, $result->source);
        $this->assertStringContainsString('15 días hábiles', $result->description);
    }

    public function testCompliancePeriodCalendarDaysAndMonths(): void
    {
        $from = new \DateTimeImmutable('2026-06-01');

        $this->assertSame('2026-06-11', $this->calculator->calculateComplianceDeadline($from, $this->law(), null, 10, 'days')->deadline->format('Y-m-d'));
        $this->assertSame('2026-07-01', $this->calculator->calculateComplianceDeadline($from, $this->law(), null, 1, 'months')->deadline->format('Y-m-d'));
    }

    public function testCompliancePeriodWithoutUnitIsBusinessDays(): void
    {
        $from = new \DateTimeImmutable('2026-06-01');
        $missing = $this->calculator->calculateComplianceDeadline($from, $this->law(), null, 10, null);
        $unknown = $this->calculator->calculateComplianceDeadline($from, $this->law(), null, 10, 'lunar');

        $this->assertSame('2026-06-15', $missing->deadline->format('Y-m-d'));
        $this->assertSame('2026-06-15', $unknown->deadline->format('Y-m-d'));
    }

    public function testComplianceFallsBackToLegalDefault(): void
    {
        $result = $this->calculator->calculateComplianceDeadline(
            new \DateTimeImmutable('2026-06-01'), $this->law(20), null, null, null,
        );

        // 20 hábiles desde el lunes 2026-06-01 → lunes 2026-06-29.
        $this->assertSame('2026-06-29', $result->deadline->format('Y-m-d'));
        $this->assertSame(\App\Service\AccessRequest\ComplianceDeadline::SOURCE_LEGAL_DEFAULT, $result->source);
        $this->assertFalse($result->isExtractedFromResolution());
        $this->assertStringContainsString('por defecto (20 días hábiles', $result->description);
    }

    public function testComplianceZeroPeriodFallsBackToLegalDefault(): void
    {
        $result = $this->calculator->calculateComplianceDeadline(
            new \DateTimeImmutable('2026-06-01'), $this->law(), null, 0, 'business_days',
        );

        $this->assertSame(\App\Service\AccessRequest\ComplianceDeadline::SOURCE_LEGAL_DEFAULT, $result->source);
    }
}
