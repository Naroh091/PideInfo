<?php

namespace App\Entity;

use App\Enum\DocumentType;
use App\Repository\AccessRequestRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: AccessRequestRepository::class)]
#[ORM\HasLifecycleCallbacks]
#[ORM\Index(columns: ['status'], name: 'idx_status')]
#[ORM\Index(columns: ['deadline_at'], name: 'idx_deadline')]
#[ORM\Index(columns: ['user_id'], name: 'idx_user')]
class AccessRequest
{
    // Primary status constants — the workflow POSITION only. The administrative
    // DECISION lives in $resolutionResult (orthogonal). Since the redesign the
    // position enum is 6 values: pending, sent, processing, granted, finished,
    // delayed. The three "decision" values below are DEPRECATED as positions
    // (migrated to `finished` + resolutionResult) and kept only so historical
    // StatusHistory rows and the timeline still resolve their labels.
    public const STATUS_PENDING = 'pending';               // Draft
    public const STATUS_SENT = 'sent';                     // Sent
    public const STATUS_PROCESSING = 'processing';         // In progress
    public const STATUS_GRANTED = 'granted';               // Pending reception
    public const STATUS_FINISHED = 'finished';             // Final (terminal; decision in resolutionResult)
    public const STATUS_DELAYED = 'delayed';               // Administrative silence

    /** The six live workflow positions, in lifecycle order. */
    public const POSITIONS = [
        self::STATUS_PENDING,
        self::STATUS_SENT,
        self::STATUS_PROCESSING,
        self::STATUS_GRANTED,
        self::STATUS_FINISHED,
        self::STATUS_DELAYED,
    ];

    /** @deprecated position — migrated to STATUS_FINISHED + resolutionResult. */
    public const STATUS_GRANTED_COMPLETED = 'granted_completed';
    /** @deprecated position — migrated to STATUS_FINISHED + resolutionResult. */
    public const STATUS_PARTIALLY_GRANTED = 'partially_granted';
    /** @deprecated position — migrated to STATUS_FINISHED + resolutionResult. */
    public const STATUS_DENIED = 'denied';
    /** @deprecated position — migrated to STATUS_FINISHED + resolutionResult. */
    public const STATUS_INADMITTED = 'inadmitted';

    // Derived internal state (getInternalState) — what the app SHOWS as "where
    // is this expediente", collapsing position + resolution + complaint + court
    // into one of eight values. This is the single classifier; UI must read it,
    // never re-derive the precedence.
    public const INTERNAL_DRAFT = 'draft';                   // Draft (pending)
    public const INTERNAL_SENT = 'sent';                     // Sent
    public const INTERNAL_PROCESSING = 'processing';         // In progress
    public const INTERNAL_PENDING_RECEPTION = 'pending_reception'; // Pending reception (granted)
    public const INTERNAL_FINISHED = 'finished';             // Final
    public const INTERNAL_SILENCE = 'silence';               // Administrative silence (delayed)
    public const INTERNAL_IN_COMPLAINT = 'in_complaint';     // In complaint proceedings
    public const INTERNAL_IN_COURT = 'in_court';             // In court proceedings

    // Resolution result — what the administration actually decided.
    // Orthogonal to $status (which tracks where we are in the workflow). NULL until resolved.
    public const RESULT_GRANTED = 'granted';
    public const RESULT_PARTIALLY_GRANTED = 'partially_granted';
    public const RESULT_DENIED = 'denied';
    public const RESULT_INADMITTED = 'inadmitted';
    public const RESULT_SILENCE = 'silence';

    // Complaint status: "no complaint" sentinel value
    public const COMPLAINT_NONE = 'none';

    // Court status constants
    public const COURT_NONE = 'none';
    public const COURT_IN_COURT = 'in_court';
    public const COURT_GRANTED = 'court_granted';
    public const COURT_DENIED = 'court_denied';

    // Third party allegations status constants
    public const THIRD_PARTY_NONE = 'none';
    public const THIRD_PARTY_PENDING = 'pending';
    public const THIRD_PARTY_RECEIVED = 'received';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $externalId = null;

    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $alternativeReferences = null;

    /**
     * Pending portal notifications reported by the agent when auto-accept is off.
     * Each entry: {notificationId, tipo, concepto, fechaEmision, fechaCaducidad, esComunicacion, reportedAt}
     * Replaced wholesale on each agent report — the portal is the source of truth.
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $pendingPortalNotifications = null;

    /**
     * Free-form key-value bag for cached AI artifacts and other lightweight metadata.
     * Reserved keys:
     * - success_analysis: {fingerprint: string, result: array, computedAt: ISO8601}
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $metadata = null;

    #[ORM\Column(length: 255)]
    private string $title;

    #[ORM\Column(type: Types::TEXT)]
    private string $description;

    #[ORM\Column(length: 50)]
    private string $status = self::STATUS_SENT;

    #[ORM\Column(length: 30, nullable: true)]
    private ?string $resolutionResult = null;

    #[ORM\OneToOne(mappedBy: 'accessRequest', targetEntity: AccessRequestComplaint::class, cascade: ['persist', 'remove'])]
    private ?AccessRequestComplaint $complaint = null;

    #[ORM\Column(length: 50)]
    private string $courtStatus = self::COURT_NONE;

    #[ORM\Column(length: 50)]
    private string $thirdPartyStatus = self::THIRD_PARTY_NONE;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $thirdPartyAllegationsStartedAt = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $thirdPartyAllegationsDeadlineAt = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $deadlineSuspendedAt = null;

    #[ORM\Column(nullable: true)]
    private ?int $suspendedDaysRemaining = null;

    /**
     * Null for anonymous drafts created from the public `/redactar` flow.
     * They live referenced only in the visitor's session until claimed on
     * registration/login (AnonymousDraftClaimer) or purged.
     */
    #[ORM\ManyToOne(targetEntity: User::class, inversedBy: 'accessRequests')]
    #[ORM\JoinColumn(nullable: true)]
    private ?User $user = null;

    #[ORM\ManyToOne(targetEntity: Organization::class, inversedBy: 'accessRequests')]
    #[ORM\JoinColumn(nullable: true)]
    private ?Organization $organization = null;

    /**
     * Team visibility gate (spec §3.5): belonging to the same organization is
     * NOT enough — the owner must share the record with an explicit act.
     * Drafts start personal (`organization = NULL`, `shared = false`); only
     * "Share with the team" sets both.
     */
    #[ORM\Column(options: ['default' => false])]
    private bool $sharedWithOrganization = false;

    #[ORM\ManyToOne(targetEntity: PublicBody::class)]
    #[ORM\JoinColumn(nullable: false)]
    private PublicBody $publicBody;

    #[ORM\ManyToOne(targetEntity: PublicBody::class)]
    #[ORM\JoinColumn(nullable: true)]
    private ?PublicBody $originalPublicBody = null;

    /**
     * Target DIR3 Unidad when the request travels via the REG channel. Null
     * for AGE / email submissions. The picker enforces a value before dispatch.
     */
    #[ORM\ManyToOne(targetEntity: RegDestination::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?RegDestination $regDestination = null;

    /**
     * REG step 2 is split into two textareas (≤4000 chars each). For REG-bound
     * requests these are the source of truth and the agent sends them verbatim;
     * `description` is kept around for AGE / email and for IA generation that
     * targets those channels.
     */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $expone = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $solicita = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $redirectedAt = null;

    #[ORM\ManyToOne(targetEntity: ApplicableLaw::class)]
    #[ORM\JoinColumn(nullable: false)]
    private ApplicableLaw $applicableLaw;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $sentAt = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $acknowledgedAt = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $processingStartedAt = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $resolvedAt = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $deadlineAt = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $originalDeadlineAt = null;

    #[ORM\Column]
    private int $extensionCount = 0;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $extensionReason = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $resolutionNotes = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    /** @var Collection<int, Document> */
    #[ORM\OneToMany(targetEntity: Document::class, mappedBy: 'accessRequest', cascade: ['persist', 'remove'])]
    #[ORM\OrderBy(['documentDate' => 'ASC', 'createdAt' => 'ASC'])]
    private Collection $documents;

    /** @var Collection<int, StatusHistory> */
    #[ORM\OneToMany(targetEntity: StatusHistory::class, mappedBy: 'accessRequest', cascade: ['persist', 'remove'])]
    #[ORM\OrderBy(['createdAt' => 'DESC', 'id' => 'DESC'])]
    private Collection $statusHistory;

    /** @var Collection<int, DeadlineHistory> */
    #[ORM\OneToMany(targetEntity: DeadlineHistory::class, mappedBy: 'accessRequest', cascade: ['persist', 'remove'])]
    #[ORM\OrderBy(['createdAt' => 'DESC'])]
    private Collection $deadlineHistory;

    /** @var Collection<int, CustomDeadline> */
    #[ORM\OneToMany(targetEntity: CustomDeadline::class, mappedBy: 'accessRequest', cascade: ['persist', 'remove'])]
    #[ORM\OrderBy(['deadlineAt' => 'ASC'])]
    private Collection $customDeadlines;

    /** @var Collection<int, AccessRequestListItem> */
    #[ORM\OneToMany(targetEntity: AccessRequestListItem::class, mappedBy: 'accessRequest')]
    private Collection $listItems;

    public function __construct()
    {
        $this->id = Uuid::v7();
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = new \DateTimeImmutable();
        $this->documents = new ArrayCollection();
        $this->statusHistory = new ArrayCollection();
        $this->deadlineHistory = new ArrayCollection();
        $this->customDeadlines = new ArrayCollection();
        $this->listItems = new ArrayCollection();
    }

    #[ORM\PreUpdate]
    public function onPreUpdate(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getExternalId(): ?string
    {
        return $this->externalId;
    }

    public function setExternalId(?string $externalId): static
    {
        $this->externalId = $externalId;
        return $this;
    }

    public function getAlternativeReferences(): array
    {
        return $this->alternativeReferences ?? [];
    }

    public function setAlternativeReferences(?array $alternativeReferences): static
    {
        $this->alternativeReferences = $alternativeReferences;
        return $this;
    }

    public function addAlternativeReference(string $ref): static
    {
        $refs = $this->getAlternativeReferences();
        if (!in_array($ref, $refs, true)) {
            $refs[] = $ref;
            $this->alternativeReferences = $refs;
        }
        return $this;
    }

    public function getPendingPortalNotifications(): array
    {
        return $this->pendingPortalNotifications ?? [];
    }

    public function setPendingPortalNotifications(?array $notifications): static
    {
        $this->pendingPortalNotifications = $notifications;
        return $this;
    }

    public function hasPendingPortalNotifications(): bool
    {
        return !empty($this->pendingPortalNotifications);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getMetadata(): ?array
    {
        return $this->metadata;
    }

    /**
     * @param array<string, mixed>|null $metadata
     */
    public function setMetadata(?array $metadata): static
    {
        $this->metadata = $metadata;
        return $this;
    }

    public function getMetadataValue(string $key): mixed
    {
        return $this->metadata[$key] ?? null;
    }

    public function setMetadataValue(string $key, mixed $value): static
    {
        $metadata = $this->metadata ?? [];
        if ($value === null) {
            unset($metadata[$key]);
        } else {
            $metadata[$key] = $value;
        }
        $this->metadata = $metadata === [] ? null : $metadata;
        return $this;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): static
    {
        $this->title = $title;
        return $this;
    }

    public function getDescription(): string
    {
        return $this->description;
    }

    public function setDescription(string $description): static
    {
        $this->description = $description;
        return $this;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): static
    {
        $this->status = $status;
        return $this;
    }

    public function getStatusLabel(): string
    {
        return self::labelForStatus($this->status);
    }

    /**
     * Readable label for any status value (parallel to the static
     * {@see self::statusColor()}) — lets callers that iterate over the whole
     * set of statuses (e.g. an inline status picker) label each option without
     * an entity instance. Named `labelForStatus` rather than `statusLabel` so
     * it doesn't shadow the `getStatusLabel()` getter in Twig's `.statusLabel`
     * resolution.
     */
    public static function labelForStatus(string $status): string
    {
        return match ($status) {
            self::STATUS_PENDING => 'Borrador',
            self::STATUS_SENT => 'Enviada',
            self::STATUS_PROCESSING => 'En trámite',
            self::STATUS_GRANTED => 'Pendiente de recepción',
            self::STATUS_FINISHED => 'Finalizada',
            self::STATUS_DELAYED => 'Silencio administrativo',
            // Deprecated positions — kept for historical StatusHistory rows.
            self::STATUS_GRANTED_COMPLETED => 'Concedida y completada',
            self::STATUS_PARTIALLY_GRANTED => 'Estimación parcial',
            self::STATUS_DENIED => 'Denegada',
            self::STATUS_INADMITTED => 'Inadmitida a trámite',
            default => $status,
        };
    }

    public function getResolutionResult(): ?string
    {
        return $this->resolutionResult;
    }

    public function setResolutionResult(?string $resolutionResult): static
    {
        $this->resolutionResult = $resolutionResult;
        return $this;
    }

    public function getResolutionResultLabel(): ?string
    {
        return self::labelForResolutionResult($this->resolutionResult);
    }

    /**
     * Readable label for any resolution-result value (parallel to
     * {@see self::labelForStatus()}); NULL for "no resolution yet".
     */
    public static function labelForResolutionResult(?string $result): ?string
    {
        return match ($result) {
            self::RESULT_GRANTED => 'Concesión total',
            self::RESULT_PARTIALLY_GRANTED => 'Concesión parcial',
            self::RESULT_DENIED => 'Denegación',
            self::RESULT_INADMITTED => 'Inadmisión',
            self::RESULT_SILENCE => 'Silencio administrativo',
            default => null,
        };
    }

    public function hasResolution(): bool
    {
        return $this->resolutionResult !== null;
    }

    /**
     * The administration produced an explicit decision (regardless of outcome).
     * Now keyed on the DECISION axis (resolutionResult), not the position:
     * silence is NOT an express response, NULL means no decision yet.
     */
    public function hasReceivedResponse(): bool
    {
        return in_array($this->resolutionResult, [
            self::RESULT_GRANTED,
            self::RESULT_PARTIALLY_GRANTED,
            self::RESULT_DENIED,
            self::RESULT_INADMITTED,
        ], true);
    }

    public function isInadmitted(): bool
    {
        return $this->resolutionResult === self::RESULT_INADMITTED;
    }

    public function isPartiallyGranted(): bool
    {
        return $this->resolutionResult === self::RESULT_PARTIALLY_GRANTED;
    }

    public function getComplaint(): ?AccessRequestComplaint
    {
        return $this->complaint;
    }

    public function setComplaint(?AccessRequestComplaint $complaint): static
    {
        $this->complaint = $complaint;
        if ($complaint !== null) {
            $complaint->setAccessRequest($this);
        }
        return $this;
    }

    public function getComplaintStatus(): string
    {
        return $this->complaint?->getStatus() ?? self::COMPLAINT_NONE;
    }

    public function getComplaintStatusLabel(): string
    {
        return $this->complaint?->getStatusLabel() ?? 'Sin reclamación';
    }

    /**
     * Whether there is a complaint that is legally "on the table": filed and
     * not archived. Estimadas/desestimadas count — they are outcomes of the
     * complaint route, and while present they define the expediente's story.
     */
    public function hasActiveComplaint(): bool
    {
        return $this->complaint !== null
            && $this->complaint->getStatus() !== AccessRequestComplaint::STATUS_ARCHIVED;
    }

    /**
     * Semantic color of a request status — THE place to pick these (dots,
     * chart bars, index of /solicitudes…). Same family as the pill table in
     * design/README.md: sky=in progress, emerald=success, amber=attention, red=failure.
     */
    public static function statusColor(string $status): string
    {
        return match ($status) {
            self::STATUS_PENDING => '#94a3b8',          // slate — draft
            self::STATUS_SENT => '#7dd3fc',
            self::STATUS_PROCESSING => '#38bdf8',
            self::STATUS_GRANTED => '#34d399',
            self::STATUS_FINISHED => '#10b981',
            self::STATUS_DELAYED => '#f59e0b',
            // Deprecated positions — kept for historical StatusHistory rows.
            self::STATUS_GRANTED_COMPLETED => '#10b981',
            self::STATUS_PARTIALLY_GRANTED => '#6ee7b7',
            self::STATUS_DENIED => '#f87171',
            self::STATUS_INADMITTED => '#fca5a5',
            default => '#94a3b8',
        };
    }

    public function getStatusColor(): string
    {
        return self::statusColor($this->status);
    }

    /**
     * The DERIVED internal state — the single "where is this expediente"
     * classifier that the whole app shows, collapsing the four orthogonal axes
     * (position, resolution, complaint, court) into one of eight values.
     *
     * Precedence (approved product rule):
     *   judicial > open complaint > resolved complaint > position
     *
     * A resolved complaint is classified by its OUTCOME:
     *   - dismissed / inadmitted / archived (complaint_denied, complaint_archived) → Final.
     *   - upheld, total or partial (complaint_granted) → Pending reception until
     *     the user marks the information as received (position `finished`),
     *     then Final. See internalStateFor().
     *
     * Any UI showing one combined state MUST read this — never re-derive the
     * precedence in Twig or in a repository query.
     */
    public function getInternalState(): string
    {
        return self::internalStateFor($this->status, $this->courtStatus, $this->complaint?->getStatus());
    }

    /**
     * The precedence rule, factored out so aggregation (repository counts) and
     * the instance share ONE classifier. `$complaintStatus` is null when there
     * is no complaint entity.
     */
    public static function internalStateFor(string $status, string $courtStatus, ?string $complaintStatus): string
    {
        if ($courtStatus === self::COURT_IN_COURT) {
            return self::INTERNAL_IN_COURT;
        }
        if ($complaintStatus !== null) {
            if ($complaintStatus === AccessRequestComplaint::STATUS_RECLAIMED) {
                return self::INTERNAL_IN_COMPLAINT;
            }
            // Upheld (total or partial): the administration still has to
            // deliver. Pending reception until the user closes the expediente
            // after receiving it (position `finished`, or the legacy
            // `granted_completed`). Since an upheld complaint now moves the
            // position to `granted` (DocumentEffectsApplier /
            // AccessRequestManager::moveToPendingReceptionAfterUpheldComplaint),
            // a `finished` here is a later, deliberate closure — never
            // regress it. Pure function of the three axes on purpose: legacy
            // rows whose `finished` predates the upholding are fixed by data
            // (app:complaints:fix-upheld-position), not by guessing here.
            if ($complaintStatus === AccessRequestComplaint::STATUS_GRANTED) {
                return in_array($status, [self::STATUS_FINISHED, self::STATUS_GRANTED_COMPLETED], true)
                    ? self::INTERNAL_FINISHED
                    : self::INTERNAL_PENDING_RECEPTION;
            }

            // Dismissed / inadmitted / archived → Final.
            return self::INTERNAL_FINISHED;
        }

        return match ($status) {
            self::STATUS_PENDING => self::INTERNAL_DRAFT,
            self::STATUS_SENT => self::INTERNAL_SENT,
            self::STATUS_PROCESSING => self::INTERNAL_PROCESSING,
            self::STATUS_GRANTED => self::INTERNAL_PENDING_RECEPTION,
            self::STATUS_DELAYED => self::INTERNAL_SILENCE,
            self::STATUS_FINISHED => self::INTERNAL_FINISHED,
            // Deprecated positions still lingering before/around migration.
            self::STATUS_GRANTED_COMPLETED,
            self::STATUS_PARTIALLY_GRANTED,
            self::STATUS_DENIED,
            self::STATUS_INADMITTED => self::INTERNAL_FINISHED,
            default => self::INTERNAL_PROCESSING,
        };
    }

    /** The eight internal states in display order. */
    public const INTERNAL_STATES = [
        self::INTERNAL_DRAFT,
        self::INTERNAL_SENT,
        self::INTERNAL_PROCESSING,
        self::INTERNAL_PENDING_RECEPTION,
        self::INTERNAL_SILENCE,
        self::INTERNAL_IN_COMPLAINT,
        self::INTERNAL_IN_COURT,
        self::INTERNAL_FINISHED,
    ];

    public function getInternalStateLabel(): string
    {
        return self::labelForInternalState($this->getInternalState());
    }

    public static function labelForInternalState(string $internalState): string
    {
        return match ($internalState) {
            self::INTERNAL_DRAFT => 'Borrador',
            self::INTERNAL_SENT => 'Enviada',
            self::INTERNAL_PROCESSING => 'En trámite',
            self::INTERNAL_PENDING_RECEPTION => 'Pendiente de recepción',
            self::INTERNAL_FINISHED => 'Finalizada',
            self::INTERNAL_SILENCE => 'Silencio administrativo',
            self::INTERNAL_IN_COMPLAINT => 'En proceso de reclamación',
            self::INTERNAL_IN_COURT => 'En proceso judicial',
            default => $internalState,
        };
    }

    public function getInternalStateColor(): string
    {
        return self::colorForInternalState($this->getInternalState());
    }

    public static function colorForInternalState(string $internalState): string
    {
        return match ($internalState) {
            self::INTERNAL_DRAFT => '#94a3b8',            // slate
            self::INTERNAL_SENT => '#7dd3fc',             // sky
            self::INTERNAL_PROCESSING => '#38bdf8',       // sky
            self::INTERNAL_PENDING_RECEPTION => '#34d399',// light emerald
            self::INTERNAL_FINISHED => '#10b981',         // emerald
            self::INTERNAL_SILENCE => '#f59e0b',          // amber
            self::INTERNAL_IN_COMPLAINT => '#f59e0b',     // amber (complaint track)
            self::INTERNAL_IN_COURT => '#8b5cf6',         // violet (court track)
            default => '#94a3b8',
        };
    }

    /**
     * Back-compat aliases: the old "effective" label/color now resolve through
     * the single {@see getInternalState()} classifier, so every existing caller
     * (recent cards, activity summary, datatable, detail read-only) shows the
     * eight-state vocabulary without change.
     */
    public function getEffectiveStatusColor(): string
    {
        return $this->getInternalStateColor();
    }

    public function getEffectiveStatusLabel(): string
    {
        return $this->getInternalStateLabel();
    }

    public function getCourtStatus(): string
    {
        return $this->courtStatus;
    }

    public function setCourtStatus(string $courtStatus): static
    {
        $this->courtStatus = $courtStatus;
        return $this;
    }

    public function getCourtStatusLabel(): string
    {
        return match ($this->courtStatus) {
            self::COURT_NONE => 'Sin recurso judicial',
            self::COURT_IN_COURT => 'En vía judicial',
            self::COURT_GRANTED => 'Sentencia favorable',
            self::COURT_DENIED => 'Sentencia desfavorable',
            default => $this->courtStatus,
        };
    }

    public function getThirdPartyStatus(): string
    {
        return $this->thirdPartyStatus;
    }

    public function setThirdPartyStatus(string $thirdPartyStatus): static
    {
        $this->thirdPartyStatus = $thirdPartyStatus;
        return $this;
    }

    public function getThirdPartyStatusLabel(): string
    {
        return match ($this->thirdPartyStatus) {
            self::THIRD_PARTY_NONE => 'Sin afectación a terceros',
            self::THIRD_PARTY_PENDING => 'Alegaciones de terceros pendientes',
            self::THIRD_PARTY_RECEIVED => 'Alegaciones recibidas',
            default => $this->thirdPartyStatus,
        };
    }

    public function getThirdPartyAllegationsStartedAt(): ?\DateTimeImmutable
    {
        return $this->thirdPartyAllegationsStartedAt;
    }

    public function setThirdPartyAllegationsStartedAt(?\DateTimeImmutable $thirdPartyAllegationsStartedAt): static
    {
        $this->thirdPartyAllegationsStartedAt = $thirdPartyAllegationsStartedAt;
        return $this;
    }

    public function getThirdPartyAllegationsDeadlineAt(): ?\DateTimeImmutable
    {
        return $this->thirdPartyAllegationsDeadlineAt;
    }

    public function setThirdPartyAllegationsDeadlineAt(?\DateTimeImmutable $thirdPartyAllegationsDeadlineAt): static
    {
        $this->thirdPartyAllegationsDeadlineAt = $thirdPartyAllegationsDeadlineAt;
        return $this;
    }

    public function getDeadlineSuspendedAt(): ?\DateTimeImmutable
    {
        return $this->deadlineSuspendedAt;
    }

    public function setDeadlineSuspendedAt(?\DateTimeImmutable $deadlineSuspendedAt): static
    {
        $this->deadlineSuspendedAt = $deadlineSuspendedAt;
        return $this;
    }

    public function getSuspendedDaysRemaining(): ?int
    {
        return $this->suspendedDaysRemaining;
    }

    public function setSuspendedDaysRemaining(?int $suspendedDaysRemaining): static
    {
        $this->suspendedDaysRemaining = $suspendedDaysRemaining;
        return $this;
    }

    public function isDeadlineSuspended(): bool
    {
        return $this->deadlineSuspendedAt !== null && $this->thirdPartyStatus === self::THIRD_PARTY_PENDING;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user): static
    {
        $this->user = $user;
        return $this;
    }

    public function getOrganization(): ?Organization
    {
        return $this->organization;
    }

    public function setOrganization(?Organization $organization): static
    {
        $this->organization = $organization;
        return $this;
    }

    public function isSharedWithOrganization(): bool
    {
        return $this->sharedWithOrganization;
    }

    public function setSharedWithOrganization(bool $sharedWithOrganization): static
    {
        $this->sharedWithOrganization = $sharedWithOrganization;
        return $this;
    }

    public function getPublicBody(): PublicBody
    {
        return $this->publicBody;
    }

    public function setPublicBody(PublicBody $publicBody): static
    {
        $this->publicBody = $publicBody;
        return $this;
    }

    public function getOriginalPublicBody(): ?PublicBody
    {
        return $this->originalPublicBody;
    }

    public function setOriginalPublicBody(?PublicBody $originalPublicBody): static
    {
        $this->originalPublicBody = $originalPublicBody;
        return $this;
    }

    public function getRedirectedAt(): ?\DateTimeImmutable
    {
        return $this->redirectedAt;
    }

    public function setRedirectedAt(?\DateTimeImmutable $redirectedAt): static
    {
        $this->redirectedAt = $redirectedAt;
        return $this;
    }

    public function wasRedirected(): bool
    {
        return $this->originalPublicBody !== null;
    }

    public function getRegDestination(): ?RegDestination
    {
        return $this->regDestination;
    }

    public function setRegDestination(?RegDestination $regDestination): static
    {
        $this->regDestination = $regDestination;
        return $this;
    }

    public function getExpone(): ?string
    {
        return $this->expone;
    }

    public function setExpone(?string $expone): static
    {
        $this->expone = $expone;
        return $this;
    }

    public function getSolicita(): ?string
    {
        return $this->solicita;
    }

    public function setSolicita(?string $solicita): static
    {
        $this->solicita = $solicita;
        return $this;
    }

    /**
     * `(expone, solicita)` ready to feed the REG step 2 form. Empty strings
     * stand in for nulls so the agent never has to null-check.
     *
     * @return array{expone: string, solicita: string}
     */
    public function getRegBody(): array
    {
        return [
            'expone' => $this->expone ?? '',
            'solicita' => $this->solicita ?? '',
        ];
    }

    public function getApplicableLaw(): ApplicableLaw
    {
        return $this->applicableLaw;
    }

    public function setApplicableLaw(ApplicableLaw $applicableLaw): static
    {
        $this->applicableLaw = $applicableLaw;
        return $this;
    }

    public function getSentAt(): ?\DateTimeImmutable
    {
        return $this->sentAt;
    }

    public function setSentAt(?\DateTimeImmutable $sentAt): static
    {
        $this->sentAt = $sentAt;
        return $this;
    }

    public function getAcknowledgedAt(): ?\DateTimeImmutable
    {
        return $this->acknowledgedAt;
    }

    public function setAcknowledgedAt(?\DateTimeImmutable $acknowledgedAt): static
    {
        $this->acknowledgedAt = $acknowledgedAt;
        return $this;
    }

    public function getProcessingStartedAt(): ?\DateTimeImmutable
    {
        return $this->processingStartedAt;
    }

    public function setProcessingStartedAt(?\DateTimeImmutable $processingStartedAt): static
    {
        $this->processingStartedAt = $processingStartedAt;
        return $this;
    }

    public function getResolvedAt(): ?\DateTimeImmutable
    {
        return $this->resolvedAt;
    }

    public function setResolvedAt(?\DateTimeImmutable $resolvedAt): static
    {
        $this->resolvedAt = $resolvedAt;
        return $this;
    }

    public function getDeadlineAt(): ?\DateTimeImmutable
    {
        return $this->deadlineAt;
    }

    public function setDeadlineAt(?\DateTimeImmutable $deadlineAt): static
    {
        $this->deadlineAt = $deadlineAt;
        return $this;
    }

    public function getOriginalDeadlineAt(): ?\DateTimeImmutable
    {
        return $this->originalDeadlineAt;
    }

    public function setOriginalDeadlineAt(?\DateTimeImmutable $originalDeadlineAt): static
    {
        $this->originalDeadlineAt = $originalDeadlineAt;
        return $this;
    }

    public function getComplaintDeadlineAt(): ?\DateTimeImmutable
    {
        return $this->complaint?->getDeadlineAt();
    }

    public function getComplianceDeadlineAt(): ?\DateTimeImmutable
    {
        return $this->complaint?->getComplianceDeadlineAt();
    }

    public function getExtensionCount(): int
    {
        return $this->extensionCount;
    }

    public function setExtensionCount(int $extensionCount): static
    {
        $this->extensionCount = $extensionCount;
        return $this;
    }

    public function incrementExtensionCount(): static
    {
        $this->extensionCount++;
        return $this;
    }

    public function canExtend(): bool
    {
        return $this->extensionCount < $this->applicableLaw->getMaxExtensions();
    }

    public function getExtensionReason(): ?string
    {
        return $this->extensionReason;
    }

    public function setExtensionReason(?string $extensionReason): static
    {
        $this->extensionReason = $extensionReason;
        return $this;
    }

    public function getResolutionNotes(): ?string
    {
        return $this->resolutionNotes;
    }

    public function setResolutionNotes(?string $resolutionNotes): static
    {
        $this->resolutionNotes = $resolutionNotes;
        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /** @return Collection<int, Document> */
    public function getDocuments(): Collection
    {
        return $this->documents;
    }

    /**
     * The editable HTML draft of the complaint, if any.
     *
     * `DocumentType::Complaint` is overloaded — both the user's editable
     * draft (HTML) and the signed PDF instance returned by the CTBG sede
     * carry that type. Templates and controllers that want the draft (to
     * load it in Trix or offer "Continuar") must filter by mime type so the
     * signed PDF doesn't get fed into the editor as if it were HTML.
     *
     * Saving creates a new Document each time, so multiple HTML drafts can
     * accumulate. Always return the most recent one — that's what the user
     * sees when they reopen the editor.
     */
    public function getComplaintDraftDocument(): ?Document
    {
        $latest = null;
        foreach ($this->documents as $document) {
            if ($document->getType() !== DocumentType::Complaint
                || $document->getMimeType() !== 'text/html') {
                continue;
            }
            if ($latest === null || $document->getCreatedAt() > $latest->getCreatedAt()) {
                $latest = $document;
            }
        }
        return $latest;
    }

    public function addDocument(Document $document): static
    {
        if (!$this->documents->contains($document)) {
            $this->documents->add($document);
            $document->setAccessRequest($this);
        }
        return $this;
    }

    public function removeDocument(Document $document): static
    {
        if ($this->documents->removeElement($document)) {
            if ($document->getAccessRequest() === $this) {
                $document->setAccessRequest(null);
            }
        }
        return $this;
    }

    /** @return Collection<int, StatusHistory> */
    public function getStatusHistory(): Collection
    {
        return $this->statusHistory;
    }

    public function addStatusHistory(StatusHistory $statusHistory): static
    {
        if (!$this->statusHistory->contains($statusHistory)) {
            $this->statusHistory->add($statusHistory);
            $statusHistory->setAccessRequest($this);
        }
        return $this;
    }

    /** @return Collection<int, DeadlineHistory> */
    public function getDeadlineHistory(): Collection
    {
        return $this->deadlineHistory;
    }

    public function addDeadlineHistory(DeadlineHistory $deadlineHistory): static
    {
        if (!$this->deadlineHistory->contains($deadlineHistory)) {
            $this->deadlineHistory->add($deadlineHistory);
            $deadlineHistory->setAccessRequest($this);
        }
        return $this;
    }

    /** @return Collection<int, CustomDeadline> */
    public function getCustomDeadlines(): Collection
    {
        return $this->customDeadlines;
    }

    public function addCustomDeadline(CustomDeadline $customDeadline): static
    {
        if (!$this->customDeadlines->contains($customDeadline)) {
            $this->customDeadlines->add($customDeadline);
            $customDeadline->setAccessRequest($this);
        }
        return $this;
    }

    public function removeCustomDeadline(CustomDeadline $customDeadline): static
    {
        if ($this->customDeadlines->removeElement($customDeadline)) {
            if ($customDeadline->getAccessRequest() === $this) {
                // No need to set null since it's required
            }
        }
        return $this;
    }

    public function isDeadlinePassed(): bool
    {
        if ($this->deadlineAt === null) {
            return false;
        }
        // An explicit decision (any outcome, including partial grants and
        // inadmissions) means there is no silencio administrativo to flag.
        if ($this->hasReceivedResponse()) {
            return false;
        }
        return $this->deadlineAt < new \DateTimeImmutable('today');
    }

    public function getDaysUntilDeadline(): int
    {
        if ($this->deadlineAt === null) {
            return 0;
        }
        $today = new \DateTimeImmutable('today');
        $interval = $today->diff($this->deadlineAt);
        return $interval->invert ? -$interval->days : $interval->days;
    }

    public function isComplaintDeadlinePassed(): bool
    {
        return $this->complaint?->isDeadlinePassed() ?? false;
    }

    public function getDaysUntilComplaintDeadline(): int
    {
        return $this->complaint?->getDaysUntilDeadline() ?? 0;
    }

    /**
     * Claimable resolutions with a ONE-MONTH deadline (inadmission, denial,
     * partial grant). A full grant has its own "pending reception" banner
     * without this deadline, and silence has an open-ended deadline.
     */
    public function isClaimableResolution(): bool
    {
        return in_array($this->resolutionResult, [
            self::RESULT_DENIED,
            self::RESULT_INADMITTED,
            self::RESULT_PARTIALLY_GRANTED,
        ], true);
    }

    /**
     * Notification date of the resolution: best available proxy. Prefers the
     * most recent Response/Notification document date (documentDate, falling
     * back to createdAt) and falls back to resolvedAt when there is no
     * document (manually recorded resolution).
     */
    public function getResolutionNotifiedAt(): ?\DateTimeImmutable
    {
        /** @var \DateTimeImmutable|null $latest */
        $latest = null;
        foreach ($this->documents as $document) {
            if ($document->getType() !== DocumentType::Response
                && $document->getType() !== DocumentType::Notification) {
                continue;
            }
            $candidate = $document->getDocumentDate() ?? $document->getCreatedAt();
            // createdAt is a datetime: normalize to midnight for day comparison.
            $candidate = \DateTimeImmutable::createFromInterface($candidate)->setTime(0, 0);
            if ($latest === null || $candidate > $latest) {
                $latest = $candidate;
            }
        }

        return $latest ?? $this->resolvedAt;
    }

    /**
     * Claim deadline: ONE MONTH from notification, date-to-date
     * (Ley 39/2015 art. 30.4 — counting starts the day after, so expiry falls
     * on the same day number of the following month; the last day of the
     * month when that day does not exist).
     * Null when there is no claimable resolution or no known date.
     */
    public function getClaimDeadlineAt(): ?\DateTimeImmutable
    {
        if (!$this->isClaimableResolution()) {
            return null;
        }
        $notifiedAt = $this->getResolutionNotifiedAt();
        if ($notifiedAt === null) {
            return null;
        }

        $year = (int) $notifiedAt->format('Y');
        $month = (int) $notifiedAt->format('n');
        $day = (int) $notifiedAt->format('j');
        $month++;
        if ($month > 12) {
            $month = 1;
            $year++;
        }
        $lastDay = (int) (new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))->modify('last day of this month')->format('j');

        return $notifiedAt->setDate($year, $month, min($day, $lastDay));
    }

    /**
     * Calendar days until the claim deadline. Negative when expired.
     * Null when the deadline cannot be computed (unknown notification date).
     */
    public function getDaysUntilClaimDeadline(): ?int
    {
        $deadline = $this->getClaimDeadlineAt();
        if ($deadline === null) {
            return null;
        }
        $today = new \DateTimeImmutable('today');
        $interval = $today->diff($deadline);
        return $interval->invert ? -$interval->days : $interval->days;
    }

    public function isClaimDeadlinePassed(): bool
    {
        $deadline = $this->getClaimDeadlineAt();
        if ($deadline === null) {
            return false;
        }

        return new \DateTimeImmutable('today') > $deadline;
    }

    /**
     * Legal claim window open: claimable resolution, no complaint filed yet,
     * deadline not expired. Shown when no date is known (we cannot let it lapse).
     */
    public function isClaimWindowOpen(): bool
    {
        if (!$this->isClaimableResolution()) {
            return false;
        }
        if ($this->complaint !== null) {
            return false;
        }
        if ($this->getResolutionNotifiedAt() === null) {
            return true;
        }

        return !$this->isClaimDeadlinePassed();
    }

    public function isComplianceDeadlinePassed(): bool
    {
        return $this->complaint?->isComplianceDeadlinePassed() ?? false;
    }

    public function getDaysUntilComplianceDeadline(): int
    {
        return $this->complaint?->getDaysUntilComplianceDeadline() ?? 0;
    }

    public function isActive(): bool
    {
        return !in_array($this->status, [self::STATUS_GRANTED, self::STATUS_FINISHED], true)
            || $this->complaint?->getStatus() === AccessRequestComplaint::STATUS_RECLAIMED
            || $this->courtStatus === self::COURT_IN_COURT;
    }

    /** @return Collection<int, AccessRequestListItem> */
    public function getListItems(): Collection
    {
        return $this->listItems;
    }

    /** @return AccessRequestList[] */
    public function getLists(): array
    {
        return $this->listItems->map(fn(AccessRequestListItem $item) => $item->getList())->toArray();
    }

    public function __toString(): string
    {
        return $this->title;
    }
}
