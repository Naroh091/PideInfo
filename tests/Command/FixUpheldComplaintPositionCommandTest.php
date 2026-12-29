<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\FixUpheldComplaintPositionCommand;
use App\Entity\AccessRequest;
use App\Entity\AccessRequestComplaint;
use App\Entity\StatusHistory;
use PHPUnit\Framework\TestCase;

/**
 * Detección de expedientes antiguos con reclamación estimada que siguen en
 * `finished` por la denegación original (el `finished` es ANTERIOR a la
 * estimación) frente a los que el usuario cerró después de recibir.
 */
final class FixUpheldComplaintPositionCommandTest extends TestCase
{
    private static function row(string $type, string $from, string $to, string $at): StatusHistory
    {
        $row = new StatusHistory();
        $row->setStatusType($type);
        $row->setFromStatus($from);
        $row->setToStatus($to);
        $row->setCreatedAt(new \DateTimeImmutable($at));

        return $row;
    }

    public function testFinishedBeforeUpholdingNeedsRepair(): void
    {
        self::assertTrue(FixUpheldComplaintPositionCommand::needsRepair([
            self::row(StatusHistory::TYPE_STATUS, AccessRequest::STATUS_PROCESSING, AccessRequest::STATUS_FINISHED, '2026-04-15'),
            self::row(StatusHistory::TYPE_COMPLAINT, 'none', AccessRequestComplaint::STATUS_RECLAIMED, '2026-05-01'),
            self::row(StatusHistory::TYPE_COMPLAINT, AccessRequestComplaint::STATUS_RECLAIMED, AccessRequestComplaint::STATUS_GRANTED, '2026-11-30'),
        ]));
    }

    public function testFinishedAfterUpholdingIsLegitimate(): void
    {
        self::assertFalse(FixUpheldComplaintPositionCommand::needsRepair([
            self::row(StatusHistory::TYPE_STATUS, AccessRequest::STATUS_PROCESSING, AccessRequest::STATUS_FINISHED, '2026-04-15'),
            self::row(StatusHistory::TYPE_COMPLAINT, AccessRequestComplaint::STATUS_RECLAIMED, AccessRequestComplaint::STATUS_GRANTED, '2026-11-30'),
            self::row(StatusHistory::TYPE_STATUS, AccessRequest::STATUS_GRANTED, AccessRequest::STATUS_FINISHED, '2026-12-10'),
        ]));
    }

    public function testWithoutUpholdingRowHistoryIsInconclusive(): void
    {
        self::assertFalse(FixUpheldComplaintPositionCommand::needsRepair([
            self::row(StatusHistory::TYPE_STATUS, AccessRequest::STATUS_PROCESSING, AccessRequest::STATUS_FINISHED, '2026-04-15'),
        ]));
    }

    public function testTimelineOnlyComplaintRowsDoNotCountAsUpholding(): void
    {
        // Reiteración de cumplimiento: fila from == to, no es la estimación.
        self::assertTrue(FixUpheldComplaintPositionCommand::needsRepair([
            self::row(StatusHistory::TYPE_COMPLAINT, AccessRequestComplaint::STATUS_RECLAIMED, AccessRequestComplaint::STATUS_GRANTED, '2026-06-01'),
            self::row(StatusHistory::TYPE_STATUS, AccessRequest::STATUS_PROCESSING, AccessRequest::STATUS_FINISHED, '2026-04-15'),
            self::row(StatusHistory::TYPE_COMPLAINT, AccessRequestComplaint::STATUS_GRANTED, AccessRequestComplaint::STATUS_GRANTED, '2026-12-01'),
        ]));
    }
}
