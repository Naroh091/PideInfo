<?php

declare(strict_types=1);

namespace App\Tests\Service\Document;

use App\Entity\AccessRequest;
use App\Entity\AccessRequestComplaint;
use App\Entity\ApplicableLaw;
use App\Entity\DeadlineHistory;
use App\Entity\Document;
use App\Entity\StatusHistory;
use App\Enum\DocumentType;
use App\Repository\PublicBodyRepository;
use App\Service\AccessRequest\AccessRequestManager;
use App\Service\AccessRequest\DeadlineCalculator;
use App\Service\Complaint\HearingProcessManager;
use App\Service\Document\DocumentEffectsApplier;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Efectos de estado por tipo de documento, unificados para single y batch.
 * Cubre la paridad heredada (externalId de reclamación), los casos judiciales
 * nuevos (courtStatus vía changeStatus) y las comunicaciones
 * Consejo–Administración (timeline puro, sin cambio de estado).
 */
final class DocumentEffectsApplierTest extends TestCase
{
    private AccessRequestManager&MockObject $manager;

    private function applier(): DocumentEffectsApplier
    {
        $this->manager = $this->createMock(AccessRequestManager::class);

        return new DocumentEffectsApplier(
            $this->createMock(EntityManagerInterface::class),
            $this->createMock(PublicBodyRepository::class),
            $this->manager,
            $this->createMock(HearingProcessManager::class),
            new NullLogger(),
        );
    }

    public function testComplaintProcessingStartUpdatesExternalIdToLatestExpediente(): void
    {
        $accessRequest = new AccessRequest();
        $complaint = new AccessRequestComplaint();
        $complaint->setExternalId('999/2025');
        $accessRequest->setComplaint($complaint);

        $this->applier()->apply($accessRequest, $this->createMock(Document::class), [
            'documentType' => DocumentType::ComplaintProcessingStart,
            'referenceNumber' => '1252/2026',
            'documentDate' => '2026-04-24',
        ]);

        self::assertSame('1252/2026', $complaint->getExternalId());
        self::assertContains('999/2025', $complaint->getExternalIds());
        self::assertContains('1252/2026', $complaint->getExternalIds());
    }

    public function testCourtDocumentsNeverTouchExternalIds(): void
    {
        $accessRequest = new AccessRequest();
        $complaint = new AccessRequestComplaint();
        $complaint->setExternalId('1252/2026');
        $accessRequest->setComplaint($complaint);

        $this->applier()->apply($accessRequest, $this->createMock(Document::class), [
            'documentType' => DocumentType::CourtRuling,
            'referenceNumber' => 'PO 123/2026', // nº de procedimiento judicial
            'courtOutcome' => null,
        ]);

        self::assertNull($accessRequest->getExternalId());
        self::assertSame('1252/2026', $complaint->getExternalId());
    }

    public function testCourtAppealMovesRequestIntoCourt(): void
    {
        $applier = $this->applier();
        $accessRequest = new AccessRequest();

        $this->manager->expects(self::once())
            ->method('changeStatus')
            ->with($accessRequest, StatusHistory::TYPE_COURT, AccessRequest::COURT_IN_COURT, self::isType('string'));

        $applier->apply($accessRequest, $this->createMock(Document::class), [
            'documentType' => DocumentType::CourtAppeal,
        ]);
    }

    /** @return iterable<string, array{string, string}> */
    public static function rulingOutcomes(): iterable
    {
        yield 'estimatorio' => ['estimatorio', AccessRequest::COURT_GRANTED];
        yield 'parcial' => ['parcial', AccessRequest::COURT_GRANTED];
        yield 'desestimatorio' => ['desestimatorio', AccessRequest::COURT_DENIED];
        yield 'inadmisión' => ['inadmision', AccessRequest::COURT_DENIED];
    }

    /** @dataProvider rulingOutcomes */
    public function testCourtRulingMapsOutcomeToCourtStatus(string $outcome, string $expectedStatus): void
    {
        $applier = $this->applier();
        $accessRequest = new AccessRequest();

        $this->manager->expects(self::once())
            ->method('changeStatus')
            ->with($accessRequest, StatusHistory::TYPE_COURT, $expectedStatus, self::isType('string'));

        $applier->apply($accessRequest, $this->createMock(Document::class), [
            'documentType' => DocumentType::CourtRuling,
            'courtOutcome' => $outcome,
        ]);
    }

    public function testCourtRulingWithoutOutcomeOnlyWritesTimeline(): void
    {
        $applier = $this->applier();
        $accessRequest = new AccessRequest();

        $this->manager->expects(self::never())->method('changeStatus');
        $this->manager->expects(self::once())
            ->method('recordStatusEvent')
            ->with($accessRequest, 'courtStatus', AccessRequest::COURT_NONE, AccessRequest::COURT_NONE);

        $applier->apply($accessRequest, $this->createMock(Document::class), [
            'documentType' => DocumentType::CourtRuling,
            'courtOutcome' => null,
        ]);
    }

    public function testComplaintInterAdminEnsuresComplaintAndWritesTimelineOnly(): void
    {
        $applier = $this->applier();
        $accessRequest = new AccessRequest();

        $this->manager->expects(self::never())->method('changeStatus');
        $this->manager->expects(self::once())
            ->method('recordStatusEvent')
            ->with(
                $accessRequest,
                'complaint',
                AccessRequestComplaint::STATUS_RECLAIMED,
                AccessRequestComplaint::STATUS_RECLAIMED,
            );

        $applier->apply($accessRequest, $this->createMock(Document::class), [
            'documentType' => DocumentType::ComplaintInterAdmin,
            'referenceNumber' => 'REGAGE26s00054121318',
        ]);

        // Es un documento de la fase de reclamación: garantiza la entidad...
        self::assertNotNull($accessRequest->getComplaint());
        // ...y el REGAGE del registro interadministrativo sí queda como referencia de la reclamación.
        self::assertSame('REGAGE26s00054121318', $accessRequest->getComplaint()->getExternalId());
    }

    public function testResponseUsesAccessRequestStatusHintOverFreeformStatus(): void
    {
        $applier = $this->applier();
        $accessRequest = new AccessRequest();
        $accessRequest->setStatus(AccessRequest::STATUS_SENT);

        $applier->apply($accessRequest, $this->createMock(Document::class), [
            'documentType' => DocumentType::Response,
            'accessRequestStatus' => AccessRequest::STATUS_INADMITTED,
            'status' => 'concedida',
        ]);

        self::assertSame(AccessRequest::STATUS_INADMITTED, $accessRequest->getStatus());
    }

    private function requestWithLaw(): AccessRequest
    {
        $accessRequest = new AccessRequest();
        $law = new ApplicableLaw();
        $law->setName('Ley 19/2013 de transparencia');
        $law->setShortCode('LTBG');
        $accessRequest->setApplicableLaw($law);

        return $accessRequest;
    }

    /**
     * Applier wired to a REAL AccessRequestManager (real DeadlineCalculator,
     * EntityManager mocked, recordStatusEvent captured) so the complaint
     * resolution effects — position, compliance deadline, DeadlineHistory
     * audit — are asserted end to end without a database.
     *
     * @return array{DocumentEffectsApplier, \ArrayObject<int, array{string, string, string}>}
     */
    private function applierWithRealManager(): array
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $events = new \ArrayObject();

        $manager = $this->getMockBuilder(AccessRequestManager::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['recordStatusEvent'])
            ->getMock();
        $manager->method('recordStatusEvent')->willReturnCallback(
            static function (AccessRequest $r, string $type, string $from, string $to) use ($events): void {
                $events[] = [$type, $from, $to];
            },
        );
        $reflection = new \ReflectionClass(AccessRequestManager::class);
        $reflection->getProperty('em')->setValue($manager, $em);
        $reflection->getProperty('deadlineCalculator')->setValue($manager, new DeadlineCalculator());

        $applier = new DocumentEffectsApplier(
            $em,
            $this->createMock(PublicBodyRepository::class),
            $manager,
            $this->createMock(HearingProcessManager::class),
            new NullLogger(),
        );

        return [$applier, $events];
    }

    /** Request whose administration denied (position finished) and that is now in complaint. */
    private function deniedRequestInComplaint(): AccessRequest
    {
        $accessRequest = $this->requestWithLaw();
        $accessRequest->setStatus(AccessRequest::STATUS_FINISHED);
        $accessRequest->setResolutionResult(AccessRequest::RESULT_DENIED);
        $accessRequest->setResolvedAt(new \DateTimeImmutable('2026-04-15'));
        $complaint = new AccessRequestComplaint();
        $complaint->setStatus(AccessRequestComplaint::STATUS_RECLAIMED);
        $accessRequest->setComplaint($complaint);

        return $accessRequest;
    }

    private static function complianceHistory(AccessRequest $accessRequest): ?DeadlineHistory
    {
        foreach ($accessRequest->getDeadlineHistory() as $row) {
            if ($row->getDeadlineType() === DeadlineHistory::TYPE_COMPLIANCE) {
                return $row;
            }
        }

        return null;
    }

    public static function upheldLabels(): iterable
    {
        yield 'estimada' => ['estimada', AccessRequestComplaint::RESULT_UPHELD];
        yield 'estimada parcialmente' => ['estimada_parcialmente', AccessRequestComplaint::RESULT_PARTIALLY_UPHELD];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('upheldLabels')]
    public function testComplaintUpheldMovesRequestToPendingReception(string $label, string $expectedResult): void
    {
        [$applier, $events] = $this->applierWithRealManager();
        $accessRequest = $this->deniedRequestInComplaint();

        $applier->apply($accessRequest, $this->createMock(Document::class), [
            'documentType' => DocumentType::ComplaintResolution,
            'status' => $label,
            'documentDate' => '2026-06-01',
        ]);

        self::assertSame(AccessRequestComplaint::STATUS_GRANTED, $accessRequest->getComplaint()->getStatus());
        self::assertSame($expectedResult, $accessRequest->getComplaint()->getComplaintResult());
        self::assertSame(AccessRequest::STATUS_GRANTED, $accessRequest->getStatus());
        self::assertSame(AccessRequest::INTERNAL_PENDING_RECEPTION, $accessRequest->getInternalState());
        // resolvedAt = fecha en que resolvió la Administración: no se mueve ni se borra.
        self::assertSame('2026-04-15', $accessRequest->getResolvedAt()?->format('Y-m-d'));
        // La decisión original de la Administración se conserva.
        self::assertSame(AccessRequest::RESULT_DENIED, $accessRequest->getResolutionResult());
        // Historial: reclamación reclaimed→granted + posición finished→granted.
        self::assertContains([StatusHistory::TYPE_COMPLAINT, AccessRequestComplaint::STATUS_RECLAIMED, AccessRequestComplaint::STATUS_GRANTED], (array) $events);
        self::assertContains([StatusHistory::TYPE_STATUS, AccessRequest::STATUS_FINISHED, AccessRequest::STATUS_GRANTED], (array) $events);
    }

    public function testComplaintUpheldWithoutExtractedTermAppliesLegalDefault(): void
    {
        [$applier] = $this->applierWithRealManager();
        $accessRequest = $this->requestWithLaw();
        $accessRequest->setStatus(AccessRequest::STATUS_DELAYED); // silencio: sin resolvedAt
        $document = $this->createMock(Document::class);

        $applier->apply($accessRequest, $document, [
            'documentType' => DocumentType::ComplaintResolution,
            'status' => 'estimada',
            'documentDate' => '2026-06-01',
            'complianceDeadlineDate' => null,
            'compliancePeriod' => null,
            'compliancePeriodUnit' => null,
        ]);

        // Lunes 2026-06-01 + 10 días hábiles (defecto ApplicableLaw) → lunes 2026-06-15.
        self::assertSame('2026-06-15', $accessRequest->getComplaint()->getComplianceDeadlineAt()?->format('Y-m-d'));
        self::assertSame(AccessRequest::STATUS_GRANTED, $accessRequest->getStatus());
        self::assertSame('2026-06-01', $accessRequest->getResolvedAt()?->format('Y-m-d'));

        $history = self::complianceHistory($accessRequest);
        self::assertNotNull($history);
        self::assertSame(DeadlineHistory::REASON_COMPLAINT_RESOLUTION, $history->getReason());
        self::assertSame($document, $history->getTriggerDocument());
        self::assertStringContainsString('por defecto', (string) $history->getNotes());
        self::assertStringContainsString('no fija un plazo propio', (string) $history->getNotes());
    }

    public function testComplaintUpheldExtractedDateWinsOverLegalDefault(): void
    {
        [$applier] = $this->applierWithRealManager();
        $accessRequest = $this->deniedRequestInComplaint();

        $applier->apply($accessRequest, $this->createMock(Document::class), [
            'documentType' => DocumentType::ComplaintResolution,
            'status' => 'estimada',
            'documentDate' => '2026-06-01',
            'complianceDeadlineDate' => '2026-07-31',
        ]);

        self::assertSame('2026-07-31', $accessRequest->getComplaint()->getComplianceDeadlineAt()?->format('Y-m-d'));
        self::assertStringContainsString('extraído de la resolución', (string) self::complianceHistory($accessRequest)?->getNotes());
    }

    public function testComplaintUpheldExtractedPeriodWinsOverLegalDefault(): void
    {
        [$applier] = $this->applierWithRealManager();
        $accessRequest = $this->deniedRequestInComplaint();

        $applier->apply($accessRequest, $this->createMock(Document::class), [
            'documentType' => DocumentType::ComplaintResolution,
            'status' => 'estimada',
            'documentDate' => '2026-06-01',
            'compliancePeriod' => 1,
            'compliancePeriodUnit' => 'months',
        ]);

        self::assertSame('2026-07-01', $accessRequest->getComplaint()->getComplianceDeadlineAt()?->format('Y-m-d'));
        $notes = (string) self::complianceHistory($accessRequest)?->getNotes();
        self::assertStringContainsString('extraído de la resolución', $notes);
        self::assertStringContainsString('1 mes', $notes);
    }

    public function testComplaintUpheldKeepsAlreadyExpiredExtractedDeadline(): void
    {
        // Resolución subida tarde: el plazo que fijó el Consejo ya venció.
        // Se guarda igualmente para que salte la alerta de vencido.
        [$applier] = $this->applierWithRealManager();
        $accessRequest = $this->deniedRequestInComplaint();

        $applier->apply($accessRequest, $this->createMock(Document::class), [
            'documentType' => DocumentType::ComplaintResolution,
            'status' => 'estimada',
            'documentDate' => '2026-01-10',
            'complianceDeadlineDate' => '2026-01-24',
        ]);

        self::assertSame('2026-01-24', $accessRequest->getComplaint()->getComplianceDeadlineAt()?->format('Y-m-d'));
        self::assertTrue($accessRequest->isComplianceDeadlinePassed());
    }

    public static function terminalComplaintLabels(): iterable
    {
        yield 'desestimada' => ['desestimada', AccessRequestComplaint::STATUS_DENIED];
        yield 'inadmitida' => ['inadmitida', AccessRequestComplaint::STATUS_DENIED];
        yield 'archivada' => ['archivada', AccessRequestComplaint::STATUS_ARCHIVED];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('terminalComplaintLabels')]
    public function testComplaintNotUpheldLeavesRequestFinishedWithoutCompliance(string $label, string $expectedStatus): void
    {
        [$applier, $events] = $this->applierWithRealManager();
        $accessRequest = $this->deniedRequestInComplaint();

        $applier->apply($accessRequest, $this->createMock(Document::class), [
            'documentType' => DocumentType::ComplaintResolution,
            'status' => $label,
            'documentDate' => '2026-06-01',
            'complianceDeadlineDate' => '2026-07-31', // ignorado: no es estimatoria
        ]);

        self::assertSame($expectedStatus, $accessRequest->getComplaint()->getStatus());
        self::assertSame(AccessRequest::STATUS_FINISHED, $accessRequest->getStatus());
        self::assertSame(AccessRequest::INTERNAL_FINISHED, $accessRequest->getInternalState());
        self::assertNull($accessRequest->getComplaint()->getComplianceDeadlineAt());
        self::assertNull(self::complianceHistory($accessRequest));
        self::assertSame('2026-04-15', $accessRequest->getResolvedAt()?->format('Y-m-d'));
        foreach ($events as [$type]) {
            self::assertNotSame(StatusHistory::TYPE_STATUS, $type);
        }
    }

    public function testComplaintDismissedAfterSilenceSetsResolvedAt(): void
    {
        [$applier] = $this->applierWithRealManager();
        $accessRequest = $this->requestWithLaw();

        $applier->apply($accessRequest, $this->createMock(Document::class), [
            'documentType' => DocumentType::ComplaintResolution,
            'status' => 'desestimada',
            'documentDate' => '2026-06-01',
        ]);

        self::assertSame('2026-06-01', $accessRequest->getResolvedAt()?->format('Y-m-d'));
    }

    public function testReprocessedUpheldResolutionDoesNotReopenClosedRequestNorMoveCompliance(): void
    {
        // La reclamación ya estaba estimada y el usuario cerró el expediente
        // tras recibir la información: re-procesar la resolución no regresa.
        [$applier, $events] = $this->applierWithRealManager();
        $accessRequest = $this->requestWithLaw();
        $accessRequest->setStatus(AccessRequest::STATUS_FINISHED);
        $accessRequest->setResolvedAt(new \DateTimeImmutable('2026-04-15'));
        $complaint = new AccessRequestComplaint();
        $complaint->setStatus(AccessRequestComplaint::STATUS_GRANTED);
        $complaint->setComplianceDeadlineAt(new \DateTimeImmutable('2026-06-20'));
        $accessRequest->setComplaint($complaint);

        $applier->apply($accessRequest, $this->createMock(Document::class), [
            'documentType' => DocumentType::ComplaintResolution,
            'status' => 'estimada',
            'documentDate' => '2026-06-01',
            'complianceDeadlineDate' => '2026-07-31',
        ]);

        self::assertSame(AccessRequest::STATUS_FINISHED, $accessRequest->getStatus());
        self::assertSame(AccessRequest::INTERNAL_FINISHED, $accessRequest->getInternalState());
        self::assertSame('2026-04-15', $accessRequest->getResolvedAt()->format('Y-m-d'));
        self::assertSame('2026-06-20', $complaint->getComplianceDeadlineAt()?->format('Y-m-d'));
        self::assertNull(self::complianceHistory($accessRequest));
        foreach ($events as [$type]) {
            self::assertNotSame(StatusHistory::TYPE_STATUS, $type);
        }
    }

    public function testComplaintUpheldKeepsExistingComplianceDeadline(): void
    {
        [$applier] = $this->applierWithRealManager();
        $accessRequest = $this->deniedRequestInComplaint();
        $accessRequest->getComplaint()->setComplianceDeadlineAt(new \DateTimeImmutable('2026-06-20'));

        $applier->apply($accessRequest, $this->createMock(Document::class), [
            'documentType' => DocumentType::ComplaintResolution,
            'status' => 'estimada',
            'documentDate' => '2026-06-01',
        ]);

        self::assertSame('2026-06-20', $accessRequest->getComplaint()->getComplianceDeadlineAt()?->format('Y-m-d'));
        self::assertSame(AccessRequest::STATUS_GRANTED, $accessRequest->getStatus());
    }
}
