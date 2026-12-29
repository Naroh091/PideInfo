<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\AccessRequest;
use App\Entity\AccessRequestComplaint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * El clasificador único de estado interno (AccessRequest::internalStateFor):
 * judicial > reclamación abierta > reclamación resuelta (por resultado) >
 * posición de la solicitud.
 */
final class AccessRequestInternalStateTest extends TestCase
{
    public static function cases(): iterable
    {
        // Reclamación estimada (total o parcial: mismo complaint status).
        yield 'estimada + granted → pendiente de recepción' => [AccessRequest::STATUS_GRANTED, AccessRequest::COURT_NONE, AccessRequestComplaint::STATUS_GRANTED, AccessRequest::INTERNAL_PENDING_RECEPTION];
        yield 'estimada + processing (cambio manual) → pendiente de recepción' => [AccessRequest::STATUS_PROCESSING, AccessRequest::COURT_NONE, AccessRequestComplaint::STATUS_GRANTED, AccessRequest::INTERNAL_PENDING_RECEPTION];
        yield 'estimada + delayed (silencio) → pendiente de recepción' => [AccessRequest::STATUS_DELAYED, AccessRequest::COURT_NONE, AccessRequestComplaint::STATUS_GRANTED, AccessRequest::INTERNAL_PENDING_RECEPTION];
        yield 'estimada + finished (recibida y cerrada) → finalizada' => [AccessRequest::STATUS_FINISHED, AccessRequest::COURT_NONE, AccessRequestComplaint::STATUS_GRANTED, AccessRequest::INTERNAL_FINISHED];
        yield 'estimada + granted_completed (legacy) → finalizada' => [AccessRequest::STATUS_GRANTED_COMPLETED, AccessRequest::COURT_NONE, AccessRequestComplaint::STATUS_GRANTED, AccessRequest::INTERNAL_FINISHED];

        // Desestimada / inadmitida (complaint_denied) y archivada → Finalizada.
        yield 'desestimada → finalizada' => [AccessRequest::STATUS_FINISHED, AccessRequest::COURT_NONE, AccessRequestComplaint::STATUS_DENIED, AccessRequest::INTERNAL_FINISHED];
        yield 'desestimada + delayed → finalizada' => [AccessRequest::STATUS_DELAYED, AccessRequest::COURT_NONE, AccessRequestComplaint::STATUS_DENIED, AccessRequest::INTERNAL_FINISHED];
        yield 'archivada → finalizada' => [AccessRequest::STATUS_PROCESSING, AccessRequest::COURT_NONE, AccessRequestComplaint::STATUS_ARCHIVED, AccessRequest::INTERNAL_FINISHED];

        // Reclamación abierta y vía judicial (precedencia intacta).
        yield 'reclamación abierta' => [AccessRequest::STATUS_FINISHED, AccessRequest::COURT_NONE, AccessRequestComplaint::STATUS_RECLAIMED, AccessRequest::INTERNAL_IN_COMPLAINT];
        yield 'judicial manda sobre estimada' => [AccessRequest::STATUS_GRANTED, AccessRequest::COURT_IN_COURT, AccessRequestComplaint::STATUS_GRANTED, AccessRequest::INTERNAL_IN_COURT];
        yield 'judicial manda sobre desestimada' => [AccessRequest::STATUS_FINISHED, AccessRequest::COURT_IN_COURT, AccessRequestComplaint::STATUS_DENIED, AccessRequest::INTERNAL_IN_COURT];

        // Sin reclamación: según la posición.
        yield 'sin reclamación pending' => [AccessRequest::STATUS_PENDING, AccessRequest::COURT_NONE, null, AccessRequest::INTERNAL_DRAFT];
        yield 'sin reclamación sent' => [AccessRequest::STATUS_SENT, AccessRequest::COURT_NONE, null, AccessRequest::INTERNAL_SENT];
        yield 'sin reclamación processing' => [AccessRequest::STATUS_PROCESSING, AccessRequest::COURT_NONE, null, AccessRequest::INTERNAL_PROCESSING];
        yield 'sin reclamación granted' => [AccessRequest::STATUS_GRANTED, AccessRequest::COURT_NONE, null, AccessRequest::INTERNAL_PENDING_RECEPTION];
        yield 'sin reclamación delayed' => [AccessRequest::STATUS_DELAYED, AccessRequest::COURT_NONE, null, AccessRequest::INTERNAL_SILENCE];
        yield 'sin reclamación finished' => [AccessRequest::STATUS_FINISHED, AccessRequest::COURT_NONE, null, AccessRequest::INTERNAL_FINISHED];
        yield 'sin reclamación, sentencia firme' => [AccessRequest::STATUS_FINISHED, AccessRequest::COURT_GRANTED, null, AccessRequest::INTERNAL_FINISHED];
    }

    #[DataProvider('cases')]
    public function testInternalStateFor(string $status, string $court, ?string $complaintStatus, string $expected): void
    {
        self::assertSame($expected, AccessRequest::internalStateFor($status, $court, $complaintStatus));
    }

    public function testInstanceUsesTheSameClassifier(): void
    {
        $request = new AccessRequest();
        $request->setStatus(AccessRequest::STATUS_GRANTED);
        $complaint = new AccessRequestComplaint();
        $complaint->setStatus(AccessRequestComplaint::STATUS_GRANTED);
        $request->setComplaint($complaint);

        self::assertSame(AccessRequest::INTERNAL_PENDING_RECEPTION, $request->getInternalState());
        self::assertSame('Pendiente de recepción', $request->getInternalStateLabel());
    }
}
