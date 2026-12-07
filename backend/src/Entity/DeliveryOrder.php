<?php

namespace App\Entity;

use App\Enum\DeliveryMethod;
use App\Enum\DeliveryOrderStatus;
use App\Enum\DeliveryProofType;
use App\Enum\ReturnDestination;
use App\Repository\DeliveryOrderRepository;
use App\Util\AddressFormatter;
use App\Util\AnnouncementTimeWindow;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: DeliveryOrderRepository::class)]
#[ORM\Table(name: 'delivery_order')]
class DeliveryOrder
{
    public const UNLOADING_DURATION_MIN = 1;

    public const UNLOADING_DURATION_MAX = 60;

    public const UNLOADING_DURATION_DEFAULT = 10;

    /** @var list<string> */
    public const COMMENT_COLORS = ['amber', 'red', 'green', 'blue', 'orange', 'gray'];

    public const COMMENT_COLOR_DEFAULT = 'amber';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: DeliveryRoute::class, inversedBy: 'orders')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?DeliveryRoute $route = null;

    #[ORM\Column]
    private int $position = 0;

    #[ORM\Column(length: 255)]
    private string $clientName = '';

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $phone = null;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $email = null;

    #[ORM\Column(length: 512)]
    private string $address = '';

    #[ORM\Column]
    private bool $addressValid = false;

    #[ORM\Column(length: 512, nullable: true)]
    private ?string $formattedAddress = null;

    #[ORM\Column(nullable: true)]
    private ?float $lat = null;

    #[ORM\Column(nullable: true)]
    private ?float $lng = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $placeId = null;

    /** Travel time from the previous stop; null for the first order. */
    #[ORM\Column(nullable: true)]
    private ?int $travelDurationSeconds = null;

    /** Travel distance from the previous stop; null for the first order. */
    #[ORM\Column(nullable: true)]
    private ?int $travelDistanceMeters = null;

    /** Stop cargo weight in kg from the import PDF, if present. */
    #[ORM\Column(type: 'float', nullable: true)]
    private ?float $weightKg = null;

    /** Planned unloading / service time at this stop (minutes). */
    #[ORM\Column(options: ['default' => 10])]
    private int $unloadingDurationMinutes = self::UNLOADING_DURATION_DEFAULT;

    /**
     * Extra minutes the courier added to this stop's planned arrival
     * (shifts this stop and all following stops).
     */
    #[ORM\Column(options: ['default' => 0])]
    private int $arrivalDelayMinutes = 0;

    /**
     * Colored remark list, e.g. [{"id":"…","text":"Tel. Avis. 1 Tag vorher","color":"amber"}].
     *
     * @var list<array{id: string, text: string, color: string}>
     */
    #[ORM\Column(type: 'json')]
    private array $comments = [];

    /**
     * Product lines, e.g. ["1 x HZ BS Weiß / 19 mm, 120 x 60 cm / Weiß"].
     *
     * @var list<string>
     */
    #[ORM\Column(type: 'json')]
    private array $products = [];

    /**
     * Background colors from the PDF article cell, parallel to $products (e.g. "#99CCFF").
     *
     * @var list<string|null>|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $productBackgroundColors = null;

    /**
     * Indexes into $products that were delivered. Null until the stop is completed.
     *
     * @var list<int>|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $deliveredProductIndexes = null;

    /**
     * Indexes into $products that belong to the PDF "Zubehör" (accessories) table.
     *
     * @var list<int>|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $accessoryProductIndexes = null;

    #[ORM\Column(length: 32, enumType: DeliveryOrderStatus::class)]
    private DeliveryOrderStatus $status = DeliveryOrderStatus::Pending;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $completedAt = null;

    #[ORM\Column(length: 32, nullable: true, enumType: DeliveryProofType::class)]
    private ?DeliveryProofType $proofType = null;

    /** Doc1 §4 delivery outcome (A–E). */
    #[ORM\Column(length: 32, nullable: true, enumType: DeliveryMethod::class)]
    private ?DeliveryMethod $deliveryMethod = null;

    /** Neighbor name when deliveryMethod is neighbor (Doc1 C). */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $neighborName = null;

    /** Neighbor house number when deliveryMethod is neighbor. */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $neighborHouseNumber = null;

    /** Set when Lieferbestätigung email was sent (typically Abgestellt / left_on_site). */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $confirmationEmailSentAt = null;

    /** Set when Lieferankündigung (day-before delivery announcement) email was sent. */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $announcementEmailSentAt = null;

    /** Set when the last Lieferankündigung send attempt failed (SMTP / provider). */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $announcementEmailFailedAt = null;

    /**
     * What the last announcement told the customer: time window, pickup vs delivery,
     * and the route date. A later shift makes the mail icon unsent again.
     *
     * @var array{window: string, pickupOnly: bool, scheduledDate: string|null}|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $announcementEmailContext = null;

    #[ORM\Column(length: 512, nullable: true)]
    private ?string $proofPath = null;

    #[ORM\Column(length: 128, nullable: true)]
    private ?string $proofMime = null;

    /**
     * Free-text notes entered by the courier at the stop.
     *
     * @var list<array{id: string, text: string}>
     */
    #[ORM\Column(type: 'json')]
    private array $courierComments = [];

    /** Warehouse disposition for returned / exchanged goods (Retourschein). */
    #[ORM\Column(length: 32, nullable: true, enumType: ReturnDestination::class)]
    private ?ReturnDestination $returnDestination = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getRoute(): ?DeliveryRoute
    {
        return $this->route;
    }

    public function setRoute(?DeliveryRoute $route): static
    {
        $this->route = $route;

        return $this;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function setPosition(int $position): static
    {
        $this->position = $position;

        return $this;
    }

    public function getClientName(): string
    {
        return $this->clientName;
    }

    public function setClientName(string $clientName): static
    {
        $this->clientName = trim($clientName);

        return $this;
    }

    public function getPhone(): ?string
    {
        return $this->phone;
    }

    public function setPhone(?string $phone): static
    {
        $phone = null !== $phone ? trim($phone) : null;
        $this->phone = '' === $phone ? null : $phone;

        return $this;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(?string $email): static
    {
        $email = null !== $email ? trim($email) : null;
        $this->email = '' === $email ? null : $email;

        return $this;
    }

    public function getAddress(): string
    {
        return $this->address;
    }

    public function setAddress(string $address): static
    {
        $this->address = trim($address);

        return $this;
    }

    public function isAddressValid(): bool
    {
        return $this->addressValid;
    }

    public function setAddressValid(bool $addressValid): static
    {
        $this->addressValid = $addressValid;

        return $this;
    }

    public function getFormattedAddress(): ?string
    {
        return $this->formattedAddress;
    }

    public function setFormattedAddress(?string $formattedAddress): static
    {
        $formattedAddress = null !== $formattedAddress ? trim($formattedAddress) : null;
        $this->formattedAddress = '' === $formattedAddress ? null : $formattedAddress;

        return $this;
    }

    public function getLat(): ?float
    {
        return $this->lat;
    }

    public function setLat(?float $lat): static
    {
        $this->lat = $lat;

        return $this;
    }

    public function getLng(): ?float
    {
        return $this->lng;
    }

    public function setLng(?float $lng): static
    {
        $this->lng = $lng;

        return $this;
    }

    public function getPlaceId(): ?string
    {
        return $this->placeId;
    }

    public function setPlaceId(?string $placeId): static
    {
        $placeId = null !== $placeId ? trim($placeId) : null;
        $this->placeId = '' === $placeId ? null : $placeId;

        return $this;
    }

    public function getTravelDurationSeconds(): ?int
    {
        return $this->travelDurationSeconds;
    }

    public function setTravelDurationSeconds(?int $travelDurationSeconds): static
    {
        $this->travelDurationSeconds = $travelDurationSeconds;

        return $this;
    }

    public function getTravelDistanceMeters(): ?int
    {
        return $this->travelDistanceMeters;
    }

    public function setTravelDistanceMeters(?int $travelDistanceMeters): static
    {
        $this->travelDistanceMeters = $travelDistanceMeters;

        return $this;
    }

    public function getWeightKg(): ?float
    {
        return $this->weightKg;
    }

    public function setWeightKg(?float $weightKg): static
    {
        $this->weightKg = $weightKg;

        return $this;
    }

    public function getUnloadingDurationMinutes(): int
    {
        return $this->unloadingDurationMinutes;
    }

    public function setUnloadingDurationMinutes(int $unloadingDurationMinutes): static
    {
        if (
            $unloadingDurationMinutes < self::UNLOADING_DURATION_MIN
            || $unloadingDurationMinutes > self::UNLOADING_DURATION_MAX
        ) {
            throw new \InvalidArgumentException(sprintf(
                'unloadingDurationMinutes must be between %d and %d',
                self::UNLOADING_DURATION_MIN,
                self::UNLOADING_DURATION_MAX,
            ));
        }

        $this->unloadingDurationMinutes = $unloadingDurationMinutes;

        return $this;
    }

    public function getArrivalDelayMinutes(): int
    {
        return $this->arrivalDelayMinutes;
    }

    public function setArrivalDelayMinutes(int $arrivalDelayMinutes): static
    {
        $this->arrivalDelayMinutes = max(0, $arrivalDelayMinutes);

        return $this;
    }

    public function addArrivalDelayMinutes(int $minutes): static
    {
        if ($minutes > 0) {
            $this->arrivalDelayMinutes += $minutes;
        }

        return $this;
    }

    /**
     * @return list<array{id: string, text: string, color: string}>
     */
    public function getComments(): array
    {
        return $this->comments;
    }

    /**
     * @param list<array{id?: mixed, text?: mixed, color?: mixed}> $comments
     */
    public function setComments(array $comments): static
    {
        $normalized = [];
        foreach ($comments as $comment) {
            if (!\is_array($comment)) {
                continue;
            }
            $text = isset($comment['text']) && \is_string($comment['text'])
                ? trim($comment['text'])
                : '';
            if ('' === $text) {
                continue;
            }

            $id = isset($comment['id']) && \is_string($comment['id'])
                ? trim($comment['id'])
                : '';
            if ('' === $id) {
                $id = self::newCommentId();
            }

            $color = isset($comment['color']) && \is_string($comment['color'])
                ? trim($comment['color'])
                : self::COMMENT_COLOR_DEFAULT;
            if (!\in_array($color, self::COMMENT_COLORS, true)) {
                $color = self::COMMENT_COLOR_DEFAULT;
            }

            $normalized[] = [
                'id' => $id,
                'text' => $text,
                'color' => $color,
            ];
        }
        $this->comments = $normalized;

        return $this;
    }

    public function getCommentsText(): ?string
    {
        $parts = [];
        foreach ($this->comments as $comment) {
            $text = trim((string) ($comment['text'] ?? ''));
            if ('' !== $text) {
                $parts[] = $text;
            }
        }

        if ([] === $parts) {
            return null;
        }

        return implode(' ', $parts);
    }

    public static function newCommentId(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * @return list<string>
     */
    public function getProducts(): array
    {
        return $this->products;
    }

    /**
     * @param list<string> $products
     */
    public function setProducts(array $products): static
    {
        $normalized = [];
        foreach ($products as $product) {
            if (!\is_string($product)) {
                continue;
            }
            $value = trim($product);
            if ('' !== $value) {
                $normalized[] = $value;
            }
        }
        $this->products = $normalized;

        return $this;
    }

    /**
     * @return list<string|null>|null
     */
    public function getProductBackgroundColors(): ?array
    {
        return $this->productBackgroundColors;
    }

    /**
     * @param list<string|null>|null $productBackgroundColors
     */
    public function setProductBackgroundColors(?array $productBackgroundColors): static
    {
        if (null === $productBackgroundColors) {
            $this->productBackgroundColors = null;

            return $this;
        }

        $normalized = [];
        foreach ($productBackgroundColors as $color) {
            if (null === $color) {
                $normalized[] = null;
                continue;
            }
            if (!\is_string($color)) {
                $normalized[] = null;
                continue;
            }
            $value = strtoupper(trim($color));
            if (1 !== preg_match('/^#[0-9A-F]{6}$/', $value)) {
                $normalized[] = null;
                continue;
            }
            $normalized[] = $value;
        }

        $this->productBackgroundColors = $normalized;

        return $this;
    }

    /**
     * @return list<int>|null
     */
    public function getDeliveredProductIndexes(): ?array
    {
        return $this->deliveredProductIndexes;
    }

    /**
     * @param list<int>|null $deliveredProductIndexes
     */
    public function setDeliveredProductIndexes(?array $deliveredProductIndexes): static
    {
        if (null === $deliveredProductIndexes) {
            $this->deliveredProductIndexes = null;

            return $this;
        }

        $normalized = [];
        foreach ($deliveredProductIndexes as $index) {
            if (!\is_int($index) && !(\is_string($index) && ctype_digit($index))) {
                continue;
            }
            $value = (int) $index;
            if ($value < 0 || !\array_key_exists($value, $this->products)) {
                continue;
            }
            $normalized[$value] = $value;
        }

        $this->deliveredProductIndexes = array_values($normalized);

        return $this;
    }

    /**
     * @return list<int>|null
     */
    public function getAccessoryProductIndexes(): ?array
    {
        return $this->accessoryProductIndexes;
    }

    /**
     * @param list<int>|null $accessoryProductIndexes
     */
    public function setAccessoryProductIndexes(?array $accessoryProductIndexes): static
    {
        if (null === $accessoryProductIndexes) {
            $this->accessoryProductIndexes = null;

            return $this;
        }

        $normalized = [];
        foreach ($accessoryProductIndexes as $index) {
            if (!\is_int($index) && !(\is_string($index) && ctype_digit($index))) {
                continue;
            }
            $value = (int) $index;
            if ($value < 0 || !\array_key_exists($value, $this->products)) {
                continue;
            }
            $normalized[$value] = $value;
        }

        $this->accessoryProductIndexes = array_values($normalized);

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getStatus(): DeliveryOrderStatus
    {
        return $this->status;
    }

    public function setStatus(DeliveryOrderStatus $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function getCompletedAt(): ?\DateTimeImmutable
    {
        return $this->completedAt;
    }

    public function setCompletedAt(?\DateTimeImmutable $completedAt): static
    {
        $this->completedAt = $completedAt;

        return $this;
    }

    public function getProofType(): ?DeliveryProofType
    {
        return $this->proofType;
    }

    public function setProofType(?DeliveryProofType $proofType): static
    {
        $this->proofType = $proofType;

        return $this;
    }

    public function getDeliveryMethod(): ?DeliveryMethod
    {
        return $this->deliveryMethod;
    }

    public function setDeliveryMethod(?DeliveryMethod $deliveryMethod): static
    {
        $this->deliveryMethod = $deliveryMethod;

        return $this;
    }

    public function getNeighborName(): ?string
    {
        return $this->neighborName;
    }

    public function setNeighborName(?string $neighborName): static
    {
        if (null === $neighborName) {
            $this->neighborName = null;

            return $this;
        }

        $trimmed = trim($neighborName);
        if ('' === $trimmed) {
            $this->neighborName = null;

            return $this;
        }

        if (mb_strlen($trimmed) > 255) {
            $trimmed = mb_substr($trimmed, 0, 255);
        }

        $this->neighborName = $trimmed;

        return $this;
    }

    public function getNeighborHouseNumber(): ?string
    {
        return $this->neighborHouseNumber;
    }

    public function setNeighborHouseNumber(?string $neighborHouseNumber): static
    {
        if (null === $neighborHouseNumber) {
            $this->neighborHouseNumber = null;

            return $this;
        }

        $trimmed = trim($neighborHouseNumber);
        if ('' === $trimmed) {
            $this->neighborHouseNumber = null;

            return $this;
        }

        if (mb_strlen($trimmed) > 64) {
            $trimmed = mb_substr($trimmed, 0, 64);
        }

        $this->neighborHouseNumber = $trimmed;

        return $this;
    }

    public function getConfirmationEmailSentAt(): ?\DateTimeImmutable
    {
        return $this->confirmationEmailSentAt;
    }

    public function setConfirmationEmailSentAt(?\DateTimeImmutable $confirmationEmailSentAt): static
    {
        $this->confirmationEmailSentAt = $confirmationEmailSentAt;

        return $this;
    }

    public function getAnnouncementEmailSentAt(): ?\DateTimeImmutable
    {
        return $this->announcementEmailSentAt;
    }

    public function setAnnouncementEmailSentAt(?\DateTimeImmutable $announcementEmailSentAt): static
    {
        $this->announcementEmailSentAt = $announcementEmailSentAt;

        return $this;
    }

    public function getAnnouncementEmailFailedAt(): ?\DateTimeImmutable
    {
        return $this->announcementEmailFailedAt;
    }

    public function setAnnouncementEmailFailedAt(?\DateTimeImmutable $announcementEmailFailedAt): static
    {
        $this->announcementEmailFailedAt = $announcementEmailFailedAt;

        return $this;
    }

    /**
     * @return array{window: string, pickupOnly: bool, scheduledDate: string|null}|null
     */
    public function getAnnouncementEmailContext(): ?array
    {
        return $this->announcementEmailContext;
    }

    /**
     * @param array{window: string, pickupOnly: bool, scheduledDate: string|null}|null $announcementEmailContext
     */
    public function setAnnouncementEmailContext(?array $announcementEmailContext): static
    {
        $this->announcementEmailContext = $announcementEmailContext;

        return $this;
    }

    /**
     * @return array{window: string, pickupOnly: bool, scheduledDate: string|null}
     */
    public function buildAnnouncementEmailContext(?string $arrivalTime): array
    {
        return [
            'window' => AnnouncementTimeWindow::fromArrivalTime($arrivalTime),
            'pickupOnly' => $this->isPickupOnly(),
            'scheduledDate' => $this->route?->getScheduledDate()?->format('Y-m-d'),
        ];
    }

    /**
     * Records the current window for an announcement that was sent before
     * a snapshot existed. Does not overwrite a snapshot from a real send.
     */
    public function captureMissingAnnouncementContext(?string $arrivalTime): bool
    {
        if (null === $this->announcementEmailSentAt) {
            return false;
        }
        if (\is_array($this->announcementEmailContext) && isset($this->announcementEmailContext['window'])) {
            return false;
        }

        $this->announcementEmailContext = $this->buildAnnouncementEmailContext($arrivalTime);

        return true;
    }

    /**
     * True while the last announcement still matches the current delivery or
     * pickup/return window. Emails sent before a window was stored stay current
     * until a snapshot is captured.
     */
    public function isAnnouncementEmailCurrent(?string $arrivalTime): bool
    {
        if (null === $this->announcementEmailSentAt) {
            return false;
        }

        $context = $this->announcementEmailContext;
        if (!\is_array($context) || !isset($context['window']) || !\is_string($context['window'])) {
            return true;
        }

        $current = $this->buildAnnouncementEmailContext($arrivalTime);

        return $context['window'] === $current['window']
            && (bool) ($context['pickupOnly'] ?? false) === $current['pickupOnly']
            && ($context['scheduledDate'] ?? null) === $current['scheduledDate'];
    }

    public function getProofPath(): ?string
    {
        return $this->proofPath;
    }

    public function setProofPath(?string $proofPath): static
    {
        $this->proofPath = $proofPath;

        return $this;
    }

    public function getProofMime(): ?string
    {
        return $this->proofMime;
    }

    public function setProofMime(?string $proofMime): static
    {
        $this->proofMime = $proofMime;

        return $this;
    }

    /**
     * @return list<array{id: string, text: string}>
     */
    public function getCourierComments(): array
    {
        return $this->courierComments;
    }

    /**
     * Joined courier notes for PDF / email consumers.
     */
    public function getCourierComment(): ?string
    {
        $parts = [];
        foreach ($this->courierComments as $comment) {
            $text = trim((string) ($comment['text'] ?? ''));
            if ('' !== $text) {
                $parts[] = $text;
            }
        }

        if ([] === $parts) {
            return null;
        }

        return implode("\n", $parts);
    }

    /**
     * @param list<array{id?: mixed, text?: mixed}> $comments
     */
    public function setCourierComments(array $comments): static
    {
        $normalized = [];
        foreach ($comments as $comment) {
            if (!\is_array($comment)) {
                continue;
            }
            $text = isset($comment['text']) && \is_string($comment['text'])
                ? trim($comment['text'])
                : '';
            if ('' === $text) {
                continue;
            }
            if (mb_strlen($text) > 2000) {
                $text = mb_substr($text, 0, 2000);
            }

            $id = isset($comment['id']) && \is_string($comment['id'])
                ? trim($comment['id'])
                : '';
            if ('' === $id) {
                $id = self::newCommentId();
            }

            $normalized[] = [
                'id' => $id,
                'text' => $text,
            ];
        }
        $this->courierComments = $normalized;

        return $this;
    }

    /**
     * Append a single note when completing / refusing (keeps existing notes).
     */
    public function setCourierComment(?string $courierComment): static
    {
        if (null === $courierComment) {
            return $this;
        }

        $trimmed = trim($courierComment);
        if ('' === $trimmed) {
            return $this;
        }

        if (mb_strlen($trimmed) > 2000) {
            $trimmed = mb_substr($trimmed, 0, 2000);
        }

        $this->courierComments[] = [
            'id' => self::newCommentId(),
            'text' => $trimmed,
        ];

        return $this;
    }

    public function getReturnDestination(): ?ReturnDestination
    {
        return $this->returnDestination;
    }

    public function setReturnDestination(?ReturnDestination $returnDestination): static
    {
        $this->returnDestination = $returnDestination;

        return $this;
    }

    public function hasProof(): bool
    {
        return null !== $this->proofPath && '' !== $this->proofPath;
    }

    /**
     * Exchange stop (TAUSCH) — true when any comment mentions TAUSCH.
     */
    public function isExchange(): bool
    {
        foreach ($this->comments as $comment) {
            $text = trim((string) ($comment['text'] ?? ''));
            if ('' !== $text && false !== mb_stripos($text, 'TAUSCH')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Pickup-only stop — true when any remark mentions Abholung / pickup
     * (used to choose the pickup announcement email instead of Lieferankündigung).
     */
    public function isPickupOnly(): bool
    {
        foreach ($this->comments as $comment) {
            $text = trim((string) ($comment['text'] ?? ''));
            if ('' === $text) {
                continue;
            }

            if (false !== mb_stripos($text, 'ABHOLUNG')
                || false !== mb_stripos($text, 'PICKUP')
                || 1 === preg_match('/\bnur\s+abhol/iu', $text)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Partial delivery — some products were not handed over (return goods).
     */
    public function isPartialDelivery(): bool
    {
        if (DeliveryMethod::Partial === $this->deliveryMethod) {
            return true;
        }

        if (DeliveryOrderStatus::Delivered !== $this->status) {
            return false;
        }

        $products = $this->getProducts();
        if ([] === $products || null === $this->deliveredProductIndexes) {
            return false;
        }

        foreach (array_keys($products) as $index) {
            if (!\in_array($index, $this->deliveredProductIndexes, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * True when undelivered / exchanged / pickup goods need a warehouse disposition (Retourschein).
     * Destination itself is set only by admin (empty by default).
     */
    public function needsReturnDestination(): bool
    {
        return DeliveryOrderStatus::Refused === $this->status
            || $this->isExchange()
            || $this->isPickupOnly()
            || $this->isPartialDelivery();
    }

    /**
     * Products that go back (full stop on refuse/exchange/pickup, undelivered subset on partial).
     *
     * @return list<string>
     */
    public function returnedProducts(): array
    {
        $products = $this->getProducts();
        if (!$this->isPartialDelivery()) {
            return $products;
        }

        $delivered = $this->deliveredProductIndexes ?? [];
        $returned = [];
        foreach ($products as $index => $product) {
            if (!\in_array($index, $delivered, true)) {
                $returned[] = $product;
            }
        }

        return $returned;
    }

    /**
     * @return array{
     *     id: int|null,
     *     position: int,
     *     clientName: string,
     *     phone: string|null,
     *     email: string|null,
     *     address: string,
     *     addressValid: bool,
     *     formattedAddress: string|null,
     *     lat: float|null,
     *     lng: float|null,
     *     placeId: string|null,
     *     travelDurationSeconds: int|null,
     *     travelDistanceMeters: int|null,
     *     travelDurationText: string|null,
     *     travelDistanceText: string|null,
     *     weightKg: float|null,
     *     unloadingDurationMinutes: int,
     *     arrivalTime: string|null,
     *     comments: list<array{id: string, text: string, color: string}>,
     *     products: list<string>,
     *     productBackgroundColors: list<string|null>|null,
     *     deliveredProductIndexes: list<int>|null,
     *     accessoryProductIndexes: list<int>|null,
     *     status: string,
     *     isExchange: bool,
     *     isPickupOnly: bool,
     *     completedAt: string|null,
     *     proofType: string|null,
     *     deliveryMethod: string|null,
     *     neighborName: string|null,
     *     neighborHouseNumber: string|null,
     *     confirmationEmailSentAt: string|null,
     *     announcementEmailSentAt: string|null,
     *     hasProof: bool,
     *     courierComments: list<array{id: string, text: string}>,
     *     courierComment: string|null,
     *     returnDestination: string|null,
     *     createdAt: string
     * }
     */
    public function toArray(?string $arrivalTime = null): array
    {
        return [
            'id' => $this->id,
            'position' => $this->position,
            'clientName' => $this->clientName,
            'phone' => $this->phone,
            'email' => $this->email,
            'address' => AddressFormatter::withoutCountry($this->address) ?? $this->address,
            'addressValid' => $this->addressValid,
            'formattedAddress' => AddressFormatter::withoutCountry($this->formattedAddress),
            'lat' => $this->lat,
            'lng' => $this->lng,
            'placeId' => $this->placeId,
            'travelDurationSeconds' => $this->travelDurationSeconds,
            'travelDistanceMeters' => $this->travelDistanceMeters,
            'travelDurationText' => null !== $this->travelDurationSeconds
                ? self::formatDuration($this->travelDurationSeconds)
                : null,
            'travelDistanceText' => null !== $this->travelDistanceMeters
                ? self::formatDistance($this->travelDistanceMeters)
                : null,
            'weightKg' => $this->weightKg,
            'unloadingDurationMinutes' => $this->unloadingDurationMinutes,
            'arrivalTime' => $arrivalTime,
            'comments' => $this->comments,
            'products' => $this->products,
            'productBackgroundColors' => $this->productBackgroundColors,
            'deliveredProductIndexes' => $this->deliveredProductIndexes,
            'accessoryProductIndexes' => $this->accessoryProductIndexes,
            'status' => $this->status->value,
            'isExchange' => $this->isExchange(),
            'isPickupOnly' => $this->isPickupOnly(),
            'completedAt' => $this->completedAt?->format(\DateTimeInterface::ATOM),
            'proofType' => $this->proofType?->value,
            'deliveryMethod' => $this->deliveryMethod?->value,
            'neighborName' => $this->neighborName,
            'neighborHouseNumber' => $this->neighborHouseNumber,
            'confirmationEmailSentAt' => $this->confirmationEmailSentAt?->format(\DateTimeInterface::ATOM),
            'announcementEmailSentAt' => $this->isAnnouncementEmailCurrent($arrivalTime)
                ? $this->announcementEmailSentAt?->format(\DateTimeInterface::ATOM)
                : null,
            'announcementEmailFailedAt' => !$this->isAnnouncementEmailCurrent($arrivalTime)
                ? $this->announcementEmailFailedAt?->format(\DateTimeInterface::ATOM)
                : null,
            'hasProof' => $this->hasProof(),
            'courierComments' => $this->courierComments,
            'courierComment' => $this->getCourierComment(),
            'returnDestination' => $this->returnDestination?->value,
            'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
        ];
    }

    private static function formatDuration(int $seconds): string
    {
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        if ($hours > 0) {
            return sprintf('%dh %d min', $hours, $minutes);
        }

        return sprintf('%d min', max(1, $minutes));
    }

    private static function formatDistance(int $meters): string
    {
        if ($meters >= 1000) {
            return sprintf('%.1f km', $meters / 1000);
        }

        return sprintf('%d m', $meters);
    }
}
