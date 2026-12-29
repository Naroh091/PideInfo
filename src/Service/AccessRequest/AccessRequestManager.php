<?php

namespace App\Service\AccessRequest;

use App\Entity\AccessRequest;
use App\Entity\AccessRequestComplaint;
use App\Entity\ApplicableLaw;
use App\Entity\DeadlineHistory;
use App\Entity\Document;
use App\Entity\PublicBody;
use App\Entity\StatusHistory;
use App\Entity\User;
use App\Service\Complaint\SuccessAnalysisWarmer;
use App\Service\UserNotificationManager;
use Doctrine\ORM\EntityManagerInterface;

class AccessRequestManager
{
    public function __construct(
        private EntityManagerInterface $em,
        private DeadlineCalculator $deadlineCalculator,
        private SuccessAnalysisWarmer $successAnalysisWarmer,
        private UserNotificationManager $notifications,
    ) {
    }

    public function create(
        User $user,
        string $title,
        string $description,
        PublicBody $publicBody,
        ApplicableLaw $applicableLaw,
        \DateTimeImmutable $sentAt,
        ?string $externalId = null,
    ): AccessRequest {
        $request = new AccessRequest();
        $request->setUser($user);
        // Privacidad por defecto (spec §3.5): nace personal.
        $request->setOrganization(null);
        $request->setTitle($title);
        $request->setDescription($description);
        $request->setPublicBody($publicBody);
        $request->setApplicableLaw($applicableLaw);
        $request->setSentAt($sentAt);
        $request->setExternalId($externalId);
        $request->setStatus(AccessRequest::STATUS_SENT);

        $deadline = $this->deadlineCalculator->calculate($sentAt, $applicableLaw);
        $request->setDeadlineAt($deadline);
        $request->setOriginalDeadlineAt($deadline);

        $deadlineHistory = new DeadlineHistory();
        $deadlineHistory->setAccessRequest($request);
        $deadlineHistory->setDeadlineType(DeadlineHistory::TYPE_RESPONSE);
        $deadlineHistory->setNewDeadline($deadline);
        $deadlineHistory->setReason(DeadlineHistory::REASON_INITIAL);
        $request->addDeadlineHistory($deadlineHistory);

        $this->recordCreation($request);

        $this->em->persist($request);
        $this->em->flush();

        return $request;
    }

    public function createRequest(AccessRequest $request, User $user): void
    {
        $request->setUser($user);
        // Privacidad por defecto (spec §3.5): nace personal.
        $request->setOrganization(null);

        $sentAt = $request->getSentAt() ?? new \DateTimeImmutable('today');
        $request->setSentAt($sentAt);

        $deadline = $this->deadlineCalculator->calculate(
            $sentAt,
            $request->getApplicableLaw()
        );
        $request->setDeadlineAt($deadline);
        $request->setOriginalDeadlineAt($deadline);

        $deadlineHistory = new DeadlineHistory();
        $deadlineHistory->setAccessRequest($request);
        $deadlineHistory->setDeadlineType(DeadlineHistory::TYPE_RESPONSE);
        $deadlineHistory->setNewDeadline($deadline);
        $deadlineHistory->setReason(DeadlineHistory::REASON_INITIAL);
        $request->addDeadlineHistory($deadlineHistory);

        $this->recordCreation($request);

        $this->em->persist($request);
        $this->em->flush();
    }

    private function recordCreation(AccessRequest $request): void
    {
        $history = new StatusHistory();
        $history->setAccessRequest($request);
        $history->setStatusType(StatusHistory::TYPE_STATUS);
        $history->setFromStatus('');
        $history->setToStatus(AccessRequest::STATUS_SENT);
        $history->setNotes(sprintf(
            'Solicitud creada. Enviada a %s el %s. Plazo: %s.',
            $request->getPublicBody()->getName(),
            $request->getSentAt()->format('d/m/Y'),
            $request->getDeadlineAt()->format('d/m/Y')
        ));
        // Sentinel: shift 1s before sentAt so this event always sorts strictly
        // older than any subsequent event whose timestamp is the request's day at 00:00
        // (e.g. an acuse whose documentDate parses to the same midnight). The template
        // displays request.sentAt for creation events, so this shift is sort-only.
        $history->setCreatedAt($request->getSentAt()->modify('-1 second'));
        $request->addStatusHistory($history);
    }

    public function extendDeadline(
        AccessRequest $request,
        int $extensionDays,
        string $reason,
        ?Document $triggerDocument = null
    ): bool {
        if (!$request->canExtend()) {
            return false;
        }

        $previousDeadline = $request->getDeadlineAt();
        $newDeadline = $this->deadlineCalculator->addBusinessDays($previousDeadline, $extensionDays);

        $request->setDeadlineAt($newDeadline);
        $request->incrementExtensionCount();
        $request->setExtensionReason($reason);

        $deadlineHistory = new DeadlineHistory();
        $deadlineHistory->setAccessRequest($request);
        $deadlineHistory->setDeadlineType(DeadlineHistory::TYPE_RESPONSE);
        $deadlineHistory->setPreviousDeadline($previousDeadline);
        $deadlineHistory->setNewDeadline($newDeadline);
        $deadlineHistory->setReason(DeadlineHistory::REASON_EXTENSION);
        $deadlineHistory->setNotes($reason);
        $deadlineHistory->setTriggerDocument($triggerDocument);
        $request->addDeadlineHistory($deadlineHistory);

        $this->em->flush();

        return true;
    }

    /**
     * Resolve the compliance deadline of an upheld complaint: the date or
     * period fixed by the resolution itself when known, otherwise the legal
     * default (ApplicableLaw::complianceAfterComplaintDays business days).
     * See DeadlineCalculator::calculateComplianceDeadline().
     */
    public function resolveComplianceDeadline(
        AccessRequest $request,
        \DateTimeImmutable $fromDate,
        ?\DateTimeImmutable $explicitDate = null,
        ?int $period = null,
        ?string $unit = null,
    ): ComplianceDeadline {
        return $this->deadlineCalculator->calculateComplianceDeadline(
            $fromDate,
            $request->getApplicableLaw(),
            $explicitDate,
            $period,
            $unit,
        );
    }

    /**
     * Store the compliance deadline on the complaint and audit it in
     * DeadlineHistory. The notes always say where the deadline came from
     * (extracted from the resolution vs. legal default) — `$extraNotes`
     * (e.g. the `[mcp/…]` tag) is appended.
     */
    public function setComplianceDeadline(
        AccessRequest $request,
        ComplianceDeadline $complianceDeadline,
        ?Document $triggerDocument = null,
        ?string $extraNotes = null,
        bool $flush = true,
    ): void {
        $complaint = $request->getComplaint();
        if ($complaint === null) {
            $complaint = new AccessRequestComplaint();
            $complaint->setAccessRequest($request);
            $request->setComplaint($complaint);
            $this->em->persist($complaint);
        }
        $previous = $complaint->getComplianceDeadlineAt();
        $complaint->setComplianceDeadlineAt($complianceDeadline->deadline);

        $notes = $complianceDeadline->description;
        if ($extraNotes !== null && trim($extraNotes) !== '') {
            $notes .= ' ' . trim($extraNotes);
        }

        $deadlineHistory = new DeadlineHistory();
        $deadlineHistory->setAccessRequest($request);
        $deadlineHistory->setDeadlineType(DeadlineHistory::TYPE_COMPLIANCE);
        $deadlineHistory->setPreviousDeadline($previous);
        $deadlineHistory->setNewDeadline($complianceDeadline->deadline);
        $deadlineHistory->setReason(DeadlineHistory::REASON_COMPLAINT_RESOLUTION);
        $deadlineHistory->setNotes($notes);
        $deadlineHistory->setTriggerDocument($triggerDocument);
        $request->addDeadlineHistory($deadlineHistory);

        if ($flush) {
            $this->em->flush();
        }
    }

    /**
     * An upheld complaint (estimada, total o parcial) means the information is
     * still to be delivered: the request goes to "Pendiente de recepción"
     * (STATUS_GRANTED) until the user marks it received (→ finished). Shared
     * by the document path (DocumentEffectsApplier) and the manual path
     * (changeStatus TYPE_COMPLAINT, MCP update_complaint_status) so both give
     * the same result.
     *
     * No-regression rule: when the complaint was ALREADY upheld before this
     * transition (same resolution re-processed, late upload), the position is
     * left alone — a `finished` there is the user closing the expediente after
     * receiving the information. On a fresh upholding, any previous position
     * (including the `finished` written by the original denial) predates the
     * council's decision and is superseded.
     *
     * resolvedAt is NOT cleared: it is the date the administration resolved
     * (response-time stats, complaint narrative) and `granted` is already a
     * resolvedAt-bearing position in changeStatus(). The resolutionResult
     * (what the administration decided) is kept as well.
     *
     * Does not flush. Returns whether the position moved.
     */
    public function moveToPendingReceptionAfterUpheldComplaint(
        AccessRequest $request,
        string $previousComplaintStatus,
        string $notes,
        ?\DateTimeImmutable $eventDate = null,
    ): bool {
        if ($previousComplaintStatus === AccessRequestComplaint::STATUS_GRANTED) {
            return false;
        }
        $previousStatus = $request->getStatus();
        if ($previousStatus === AccessRequest::STATUS_GRANTED) {
            return false;
        }

        $request->setStatus(AccessRequest::STATUS_GRANTED);
        if ($request->getResolvedAt() === null) {
            $request->setResolvedAt($eventDate ?? new \DateTimeImmutable());
        }
        if ($request->isDeadlineSuspended()) {
            $request->setDeadlineSuspendedAt(null);
            $request->setSuspendedDaysRemaining(null);
            $request->setThirdPartyStatus(AccessRequest::THIRD_PARTY_RECEIVED);
        }

        $this->recordStatusEvent($request, StatusHistory::TYPE_STATUS, $previousStatus, AccessRequest::STATUS_GRANTED, $notes, $eventDate);

        return true;
    }

    public function applyExtension(
        AccessRequest $request,
        int $extensionDays,
        string $reason,
        ?Document $triggerDocument = null
    ): bool {
        return $this->extendDeadline($request, $extensionDays, $reason, $triggerDocument);
    }

    public function extendDeadlineByLaw(
        AccessRequest $request,
        ?Document $triggerDocument = null,
        ?\DateTimeImmutable $explicitNewDeadline = null
    ): bool {
        if (!$request->canExtend()) {
            return false;
        }

        $previousDeadline = $request->getDeadlineAt();
        $previousStatus = $request->getStatus();
        $wasDelayed = $previousStatus === AccessRequest::STATUS_DELAYED;

        if ($explicitNewDeadline !== null) {
            $newDeadline = $explicitNewDeadline;
        } elseif ($wasDelayed) {
            // Issue #25: when extending after silencio administrativo, the new deadline
            // restarts from the extension's issue date (trigger document date if known,
            // otherwise today), not from the already-expired previous deadline.
            $issueDate = $triggerDocument?->getDocumentDate() ?? new \DateTimeImmutable('today');
            $newDeadline = $this->deadlineCalculator->addDuration(
                $issueDate,
                $request->getApplicableLaw()->getExtensionValue(),
                $request->getApplicableLaw()->getExtensionUnit()
            );
        } else {
            $newDeadline = $this->deadlineCalculator->calculateExtension($previousDeadline, $request->getApplicableLaw());
        }

        $request->setDeadlineAt($newDeadline);
        $request->incrementExtensionCount();
        $request->setExtensionReason('Prórroga según ' . $request->getApplicableLaw()->getShortCode());

        if ($wasDelayed) {
            // Move the request back to "En trámite" — the administration is again
            // engaged and the silencio administrativo no longer applies. Clear the
            // inferred silence verdict along with it (an explicit decision, if one
            // somehow got recorded, is never touched here).
            $request->setStatus(AccessRequest::STATUS_PROCESSING);
            if ($request->getResolutionResult() === AccessRequest::RESULT_SILENCE) {
                $request->setResolutionResult(null);
                $request->setResolvedAt(null);
            }
        }

        $deadlineHistory = new DeadlineHistory();
        $deadlineHistory->setAccessRequest($request);
        $deadlineHistory->setDeadlineType(DeadlineHistory::TYPE_RESPONSE);
        $deadlineHistory->setPreviousDeadline($previousDeadline);
        $deadlineHistory->setNewDeadline($newDeadline);
        $deadlineHistory->setReason(DeadlineHistory::REASON_EXTENSION);
        $deadlineHistory->setNotes(sprintf(
            'Prórroga según %s. Nuevo plazo: %s',
            $request->getApplicableLaw()->getShortCode(),
            $newDeadline->format('d/m/Y')
        ));
        $deadlineHistory->setTriggerDocument($triggerDocument);
        $request->addDeadlineHistory($deadlineHistory);

        // Record in timeline (StatusHistory) so the extension appears in the historial
        $statusHistory = new StatusHistory();
        $statusHistory->setAccessRequest($request);
        $statusHistory->setStatusType(StatusHistory::TYPE_STATUS);
        $statusHistory->setFromStatus($previousStatus);
        $statusHistory->setToStatus($request->getStatus());
        $statusHistory->setNotes(sprintf(
            'Prórroga según %s. Plazo anterior: %s → Nuevo plazo: %s%s',
            $request->getApplicableLaw()->getShortCode(),
            $previousDeadline->format('d/m/Y'),
            $newDeadline->format('d/m/Y'),
            $wasDelayed ? '. Silencio administrativo levantado por la prórroga: solicitud vuelve a "En trámite".' : ''
        ));
        $statusHistory->setTriggerDocument($triggerDocument);
        $request->addStatusHistory($statusHistory);

        $this->em->flush();

        return true;
    }

    /**
     * Handle processing start notification (Art. 20.1 Ley 19/2013).
     * The 1-month deadline starts from the date indicated in the document,
     * not from when the request was originally sent.
     */
    public function startProcessing(
        AccessRequest $request,
        \DateTimeImmutable $processingStartDate,
        ?Document $triggerDocument = null
    ): void {
        $previousDeadline = $request->getDeadlineAt();

        // Set processing started date
        $request->setProcessingStartedAt($processingStartDate);

        // Update status to processing
        $request->setStatus(AccessRequest::STATUS_PROCESSING);

        // Recalculate deadline from the processing start date
        $newDeadline = $this->deadlineCalculator->calculate(
            $processingStartDate,
            $request->getApplicableLaw()
        );
        $request->setDeadlineAt($newDeadline);

        // Record in deadline history
        $deadlineHistory = new DeadlineHistory();
        $deadlineHistory->setAccessRequest($request);
        $deadlineHistory->setDeadlineType(DeadlineHistory::TYPE_RESPONSE);
        $deadlineHistory->setPreviousDeadline($previousDeadline);
        $deadlineHistory->setNewDeadline($newDeadline);
        $deadlineHistory->setReason(DeadlineHistory::REASON_PROCESSING_START);
        $deadlineHistory->setNotes(sprintf(
            'Inicio de tramitación notificado. El plazo de 1 mes comienza a contar desde %s (art. 20.1 Ley 19/2013)',
            $processingStartDate->format('d/m/Y')
        ));
        $deadlineHistory->setTriggerDocument($triggerDocument);
        $request->addDeadlineHistory($deadlineHistory);

        $this->em->flush();
    }

    /**
     * Suspend the deadline due to third party rights allegations period.
     * According to Art. 19.3 of Ley 19/2013, the deadline is suspended until
     * allegations are received or the 15-day period expires.
     */
    public function suspendForThirdPartyAllegations(
        AccessRequest $request,
        \DateTimeImmutable $notificationDate,
        ?Document $triggerDocument = null,
        ?int $allegationDays = 15
    ): void {
        // Calculate days remaining until deadline
        $today = new \DateTimeImmutable('today');
        $daysRemaining = $this->deadlineCalculator->countBusinessDays($today, $request->getDeadlineAt());

        // Calculate the allegations deadline (15 business days from notification)
        $allegationsDeadline = $this->deadlineCalculator->addBusinessDays($notificationDate, $allegationDays);

        // Update request
        $request->setThirdPartyStatus(AccessRequest::THIRD_PARTY_PENDING);
        $request->setThirdPartyAllegationsStartedAt($notificationDate);
        $request->setThirdPartyAllegationsDeadlineAt($allegationsDeadline);
        $request->setDeadlineSuspendedAt($today);
        $request->setSuspendedDaysRemaining($daysRemaining);

        // Record in deadline history
        $deadlineHistory = new DeadlineHistory();
        $deadlineHistory->setAccessRequest($request);
        $deadlineHistory->setDeadlineType(DeadlineHistory::TYPE_THIRD_PARTY_ALLEGATIONS);
        $deadlineHistory->setNewDeadline($allegationsDeadline);
        $deadlineHistory->setReason(DeadlineHistory::REASON_THIRD_PARTY_SUSPENSION);
        $deadlineHistory->setNotes(sprintf(
            'Plazo suspendido por afectación a derechos de terceros. Quedan %d días hábiles cuando se reanude.',
            $daysRemaining
        ));
        $deadlineHistory->setTriggerDocument($triggerDocument);
        $request->addDeadlineHistory($deadlineHistory);

        $this->em->flush();
    }

    /**
     * Resume the deadline after third party allegations period ends.
     * The remaining days are added from the date allegations were received
     * or the allegations deadline expired.
     */
    public function resumeFromThirdPartyAllegations(
        AccessRequest $request,
        \DateTimeImmutable $resumeDate,
        ?Document $triggerDocument = null
    ): void {
        if (!$request->isDeadlineSuspended()) {
            return;
        }

        $daysRemaining = $request->getSuspendedDaysRemaining() ?? 0;
        $previousDeadline = $request->getDeadlineAt();

        // Calculate new deadline: resumeDate + remaining business days
        $newDeadline = $this->deadlineCalculator->addBusinessDays($resumeDate, $daysRemaining);

        // Update request
        $request->setThirdPartyStatus(AccessRequest::THIRD_PARTY_RECEIVED);
        $request->setDeadlineAt($newDeadline);
        $request->setDeadlineSuspendedAt(null);
        $request->setSuspendedDaysRemaining(null);

        // Record in deadline history
        $deadlineHistory = new DeadlineHistory();
        $deadlineHistory->setAccessRequest($request);
        $deadlineHistory->setDeadlineType(DeadlineHistory::TYPE_RESPONSE);
        $deadlineHistory->setPreviousDeadline($previousDeadline);
        $deadlineHistory->setNewDeadline($newDeadline);
        $deadlineHistory->setReason(DeadlineHistory::REASON_THIRD_PARTY_RESUMED);
        $deadlineHistory->setNotes(sprintf(
            'Plazo reanudado tras finalizar periodo de alegaciones de terceros. Se añaden %d días hábiles.',
            $daysRemaining
        ));
        $deadlineHistory->setTriggerDocument($triggerDocument);
        $request->addDeadlineHistory($deadlineHistory);

        $this->em->flush();
    }

    /**
     * Recalculate the deadline when the applicable law changes.
     * Uses processingStartedAt if set, otherwise sentAt as the base date.
     */
    public function recalculateDeadlineForLawChange(
        AccessRequest $request,
        ApplicableLaw $previousLaw
    ): void {
        $newLaw = $request->getApplicableLaw();

        // Skip if law hasn't actually changed
        if ($previousLaw->getId() === $newLaw->getId()) {
            return;
        }

        // Determine the base date for calculation
        // Use processingStartedAt if available (art. 20.1), otherwise sentAt
        $baseDate = $request->getProcessingStartedAt() ?? $request->getSentAt();
        if ($baseDate === null) {
            return;
        }

        $previousDeadline = $request->getDeadlineAt();
        $newDeadline = $this->deadlineCalculator->calculate($baseDate, $newLaw);

        // Update the deadline
        $request->setDeadlineAt($newDeadline);

        // Also update original deadline if no extensions have been applied
        if ($request->getExtensionCount() === 0) {
            $request->setOriginalDeadlineAt($newDeadline);
        }

        // Record in deadline history
        $deadlineHistory = new DeadlineHistory();
        $deadlineHistory->setAccessRequest($request);
        $deadlineHistory->setDeadlineType(DeadlineHistory::TYPE_RESPONSE);
        $deadlineHistory->setPreviousDeadline($previousDeadline);
        $deadlineHistory->setNewDeadline($newDeadline);
        $deadlineHistory->setReason(DeadlineHistory::REASON_LAW_CHANGE);
        $deadlineHistory->setNotes(sprintf(
            'Ley aplicable cambiada de %s a %s. Plazo recalculado desde %s.',
            $previousLaw->getShortCode(),
            $newLaw->getShortCode(),
            $baseDate->format('d/m/Y')
        ));
        $request->addDeadlineHistory($deadlineHistory);

        $this->em->flush();
    }

    /**
     * Change the status of an AccessRequest and record in StatusHistory.
     *
     * @param AccessRequest $request The access request to update
     * @param string $statusType One of: status, complaint, courtStatus
     * @param string $newStatus The new status value
     * @param string|null $notes Optional notes for the status change
     * @return bool True if successful, false if invalid status type or value
     */
    public function changeStatus(
        AccessRequest $request,
        string $statusType,
        string $newStatus,
        ?string $notes = null,
        ?string $explicitComplaintResult = null,
        ?\DateTimeImmutable $explicitComplianceDeadline = null,
    ): bool {
        // Validate status type and get current value
        $currentStatus = match ($statusType) {
            StatusHistory::TYPE_STATUS => $request->getStatus(),
            StatusHistory::TYPE_COMPLAINT => $request->getComplaintStatus(),
            StatusHistory::TYPE_COURT => $request->getCourtStatus(),
            // The resolution decision is not a workflow marking; treat the
            // "not yet resolved" case as the 'none' sentinel so it doesn't
            // trip the null guard below.
            StatusHistory::TYPE_RESOLUTION => $request->getResolutionResult() ?? 'none',
            default => null,
        };

        if ($currentStatus === null) {
            return false;
        }

        // Validate the new status value
        $validStatuses = match ($statusType) {
            // Only the 6 live positions. The decision (partial/denied/
            // inadmitted) goes through TYPE_RESOLUTION, not here.
            StatusHistory::TYPE_STATUS => AccessRequest::POSITIONS,
            StatusHistory::TYPE_COMPLAINT => [
                AccessRequest::COMPLAINT_NONE,
                AccessRequestComplaint::STATUS_RECLAIMED,
                AccessRequestComplaint::STATUS_GRANTED,
                AccessRequestComplaint::STATUS_DENIED,
                AccessRequestComplaint::STATUS_ARCHIVED,
            ],
            StatusHistory::TYPE_COURT => [
                AccessRequest::COURT_NONE,
                AccessRequest::COURT_IN_COURT,
                AccessRequest::COURT_GRANTED,
                AccessRequest::COURT_DENIED,
            ],
            StatusHistory::TYPE_RESOLUTION => [
                'none',
                AccessRequest::RESULT_GRANTED,
                AccessRequest::RESULT_PARTIALLY_GRANTED,
                AccessRequest::RESULT_DENIED,
                AccessRequest::RESULT_INADMITTED,
                AccessRequest::RESULT_SILENCE,
            ],
            default => [],
        };

        if (!in_array($newStatus, $validStatuses, true)) {
            return false;
        }

        // An explicit complaint result (e.g. "estimada parcialmente" /
        // "inadmitida") can differ from what the coarse status transition
        // would infer, and both may share the same complaint status. Apply it
        // even when the status itself doesn't move — otherwise the early
        // return below would silently drop the finer decision.
        if (
            $statusType === StatusHistory::TYPE_COMPLAINT
            && $explicitComplaintResult !== null
            && $currentStatus === $newStatus
            && $request->getComplaint() !== null
        ) {
            $request->getComplaint()->setComplaintResult($explicitComplaintResult);
            $this->applyExplicitComplianceDeadline($request, $statusType, $newStatus, $explicitComplianceDeadline, $notes);
            $this->em->flush();
            return true;
        }

        // Don't do anything if status hasn't changed — except an explicit
        // compliance deadline on an already-upheld complaint (MCP
        // update_complaint_status re-run with the council's date).
        if ($currentStatus === $newStatus) {
            if ($this->applyExplicitComplianceDeadline($request, $statusType, $newStatus, $explicitComplianceDeadline, $notes)) {
                $this->em->flush();
            }
            return true;
        }

        // Update the status
        if ($statusType === StatusHistory::TYPE_COMPLAINT) {
            if ($newStatus === AccessRequest::COMPLAINT_NONE) {
                // Remove complaint entity
                if ($request->getComplaint() !== null) {
                    $this->em->remove($request->getComplaint());
                    $request->setComplaint(null);
                }
            } else {
                // Create or update complaint entity
                $complaint = $request->getComplaint();
                if ($complaint === null) {
                    $complaint = new AccessRequestComplaint();
                    $complaint->setAccessRequest($request);
                    $request->setComplaint($complaint);
                    $this->em->persist($complaint);
                }
                $complaint->setStatus($newStatus);
                // An explicit result (estimada parcialmente / inadmitida) wins
                // over the coarse inference; otherwise infer as before.
                if ($explicitComplaintResult !== null) {
                    $complaint->setComplaintResult($explicitComplaintResult);
                } elseif ($complaint->getComplaintResult() === null) {
                    $inferred = match ($newStatus) {
                        AccessRequestComplaint::STATUS_GRANTED => AccessRequestComplaint::RESULT_UPHELD,
                        AccessRequestComplaint::STATUS_DENIED => AccessRequestComplaint::RESULT_DISMISSED,
                        AccessRequestComplaint::STATUS_ARCHIVED => AccessRequestComplaint::RESULT_ARCHIVED,
                        default => null,
                    };
                    if ($inferred !== null) {
                        $complaint->setComplaintResult($inferred);
                    }
                }
            }
        } elseif ($statusType === StatusHistory::TYPE_STATUS) {
            $request->setStatus($newStatus);

            // Under the 6-position model only two positions imply a decision
            // by themselves: `granted` (upheld, pending reception) and
            // `delayed` (silence). Other decisions (partial/denied/
            // inadmitted) are set via TYPE_RESOLUTION; `finished` infers none.
            if ($request->getResolutionResult() === null) {
                $inferred = match ($newStatus) {
                    AccessRequest::STATUS_GRANTED => AccessRequest::RESULT_GRANTED,
                    AccessRequest::STATUS_DELAYED => AccessRequest::RESULT_SILENCE,
                    default => null,
                };
                if ($inferred !== null) {
                    $request->setResolutionResult($inferred);
                }
            }

            // Reopening the request (back to a pre-decision state) invalidates any
            // previously recorded decision — otherwise the complaint generator and
            // the stats would keep narrating a resolution that no longer stands.
            if (in_array($newStatus, [
                AccessRequest::STATUS_SENT,
                AccessRequest::STATUS_PROCESSING,
                AccessRequest::STATUS_PENDING,
            ], true)) {
                $request->setResolutionResult(null);
                $request->setResolvedAt(null);
            }

            // When transitioning to "sent": ensure dates are set. Drafts no
            // longer carry provisional dates — calculate them on dispatch.
            if ($newStatus === AccessRequest::STATUS_SENT) {
                if ($request->getSentAt() === null) {
                    $request->setSentAt(new \DateTimeImmutable('today'));
                }
                if ($request->getDeadlineAt() === null) {
                    $deadline = $this->deadlineCalculator->calculate(
                        $request->getSentAt(),
                        $request->getApplicableLaw()
                    );
                    $request->setDeadlineAt($deadline);
                    if ($request->getOriginalDeadlineAt() === null) {
                        $request->setOriginalDeadlineAt($deadline);
                    }

                    $deadlineHistory = new DeadlineHistory();
                    $deadlineHistory->setAccessRequest($request);
                    $deadlineHistory->setDeadlineType(DeadlineHistory::TYPE_RESPONSE);
                    $deadlineHistory->setNewDeadline($deadline);
                    $deadlineHistory->setReason(DeadlineHistory::REASON_INITIAL);
                    $deadlineHistory->setNotes('Plazo calculado al pasar a estado "Enviada".');
                    $request->addDeadlineHistory($deadlineHistory);
                }
            }

            // If the deadline was suspended (third-party allegations) and a resolution arrives,
            // clear the suspension — the request is resolved, the suspended deadline is moot
            if ($request->isDeadlineSuspended() && in_array($newStatus, [
                AccessRequest::STATUS_GRANTED,
                AccessRequest::STATUS_FINISHED,
            ], true)) {
                $request->setDeadlineSuspendedAt(null);
                $request->setSuspendedDaysRemaining(null);
                $request->setThirdPartyStatus(AccessRequest::THIRD_PARTY_RECEIVED);
            }
        } elseif ($statusType === StatusHistory::TYPE_COURT) {
            $request->setCourtStatus($newStatus);
        } elseif ($statusType === StatusHistory::TYPE_RESOLUTION) {
            // The administration's decision, set independently of the workflow
            // status (they can legitimately diverge — e.g. granted_completed
            // with a partially_granted resolution). Does NOT touch $status.
            if ($newStatus === 'none') {
                $request->setResolutionResult(null);
                $request->setResolvedAt(null);
            } else {
                $request->setResolutionResult($newStatus);
                if ($request->getResolvedAt() === null) {
                    $request->setResolvedAt(new \DateTimeImmutable());
                }
            }
        }

        // Set complaint deadline when changing to "Reclamada"
        if ($statusType === StatusHistory::TYPE_COMPLAINT && $newStatus === AccessRequestComplaint::STATUS_RECLAIMED) {
            $complaint = $request->getComplaint();
            $complaintDeadline = (new \DateTimeImmutable())->modify('+3 months');
            $complaint->setDeadlineAt($complaintDeadline);

            $deadlineHistory = new DeadlineHistory();
            $deadlineHistory->setAccessRequest($request);
            $deadlineHistory->setDeadlineType(DeadlineHistory::TYPE_COMPLAINT);
            $deadlineHistory->setNewDeadline($complaintDeadline);
            $deadlineHistory->setReason(DeadlineHistory::REASON_INITIAL);
            $deadlineHistory->setNotes('Plazo de resolución de la reclamación establecido por cambio manual de estado');
            $request->addDeadlineHistory($deadlineHistory);
        }

        // Set resolvedAt for terminal statuses
        $terminalStatuses = [
            AccessRequest::STATUS_GRANTED,
            AccessRequest::STATUS_FINISHED,
            AccessRequestComplaint::STATUS_GRANTED,
            AccessRequestComplaint::STATUS_DENIED,
            AccessRequestComplaint::STATUS_ARCHIVED,
            AccessRequest::COURT_GRANTED,
            AccessRequest::COURT_DENIED,
        ];

        if (in_array($newStatus, $terminalStatuses, true) && $request->getResolvedAt() === null) {
            $request->setResolvedAt(new \DateTimeImmutable());
        }

        // Record in StatusHistory + dispatch notification.
        $this->recordStatusEvent($request, $statusType, $currentStatus, $newStatus, $notes ?? '');

        // Upheld complaint — same effects as the document path
        // (DocumentEffectsApplier, ComplaintResolution): the request goes to
        // "Pendiente de recepción" and gets a compliance deadline (the explicit
        // one if given, otherwise the legal default from today; an existing
        // deadline is never moved implicitly).
        if ($statusType === StatusHistory::TYPE_COMPLAINT && $newStatus === AccessRequestComplaint::STATUS_GRANTED) {
            $this->moveToPendingReceptionAfterUpheldComplaint(
                $request,
                $currentStatus,
                trim('Reclamación estimada: pendiente de recibir la información. ' . ($notes ?? '')),
            );
            if (!$this->applyExplicitComplianceDeadline($request, $statusType, $newStatus, $explicitComplianceDeadline, $notes)
                && $request->getComplaint()?->getComplianceDeadlineAt() === null
            ) {
                $this->setComplianceDeadline(
                    $request,
                    $this->resolveComplianceDeadline($request, new \DateTimeImmutable('today')),
                    null,
                    $notes,
                    flush: false,
                );
            }
        }

        $this->em->flush();

        // Pre-warm the success analysis if the request just became "complaintable",
        // so the workspace renders the informe preliminar instantly.
        $this->successAnalysisWarmer->maybeWarm($request);

        return true;
    }

    /**
     * Apply a compliance deadline given explicitly on the manual path (only
     * meaningful for an upheld complaint). Does not flush.
     */
    private function applyExplicitComplianceDeadline(
        AccessRequest $request,
        string $statusType,
        string $newStatus,
        ?\DateTimeImmutable $explicitComplianceDeadline,
        ?string $notes,
    ): bool {
        if (
            $explicitComplianceDeadline === null
            || $statusType !== StatusHistory::TYPE_COMPLAINT
            || $newStatus !== AccessRequestComplaint::STATUS_GRANTED
            || $request->getComplaint() === null
        ) {
            return false;
        }

        $this->setComplianceDeadline(
            $request,
            new ComplianceDeadline(
                $explicitComplianceDeadline,
                ComplianceDeadline::SOURCE_MANUAL,
                sprintf('Plazo de cumplimiento indicado al registrar la estimación: fecha límite %s.', $explicitComplianceDeadline->format('d/m/Y')),
            ),
            null,
            $notes,
            flush: false,
        );

        return true;
    }

    /**
     * Persist a `StatusHistory` row for `$request` and dispatch the matching
     * `UserNotification`. Single source of truth for "a status change just
     * happened" — covers both:
     *
     *  - the `changeStatus()` happy path (where this service mutates the
     *    entity itself and then logs), and
     *  - call sites that do their OWN mutation and just need the audit row
     *    + notification to fire — typically the document-analysis message
     *    handlers (`ProcessDocumentHandler` / batch variant) and the agent
     *    complaint callback. They used to inline `new StatusHistory()` and
     *    forget the notification, which is the bug class this method exists
     *    to prevent.
     *
     * The caller is still responsible for `flush()` — keeps the audit row in
     * the same transaction as the actual mutation.
     */
    public function recordStatusEvent(
        AccessRequest $request,
        string $statusType,
        string $fromStatus,
        string $toStatus,
        string $notes,
        ?\DateTimeImmutable $eventDate = null,
    ): void {
        $history = new StatusHistory();
        $history->setAccessRequest($request);
        $history->setStatusType($statusType);
        $history->setFromStatus($fromStatus);
        $history->setToStatus($toStatus);
        $history->setNotes($notes);
        if ($eventDate !== null) {
            $history->setCreatedAt($eventDate);
        }
        $this->em->persist($history);

        if ($fromStatus === $toStatus) {
            return;
        }
        $user = $request->getUser();
        if ($user === null) {
            return;
        }

        // Dedicated notification when the request becomes "Reclamada" for
        // the first time; generic status_changed for everything else.
        if (
            $statusType === StatusHistory::TYPE_COMPLAINT
            && $toStatus === AccessRequestComplaint::STATUS_RECLAIMED
            && $fromStatus !== AccessRequestComplaint::STATUS_RECLAIMED
        ) {
            $this->notifications->notifyComplaintFiled($user, $request, $fromStatus, $notes);
        } else {
            $this->notifications->notifyStatusChanged($user, $request, $fromStatus, $toStatus, $notes);
        }
    }
}
