<?php

namespace App\Entity\Inventory;

use App\Entity\Identity\Profile;
use App\Entity\Media\Media;
use App\Entity\Trait\TimestampableTrait;
use App\Enum\Inventory\ScanKind;
use App\Enum\Inventory\ScanStatus;
use App\Repository\Inventory\ScanRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * La trace d'un scan, réussi ou non, gardée pour mesurer la fiabilité
 * (critère de validation de la fonctionnalité).
 *
 * La technologie est imposée par le module et pas encore connue :
 * provider et rawData existent pour ne pas la figer dans le schéma.
 *
 * durationMs : le temps de l'analyse côté serveur (toute la chaîne de
 * modèles), en colonne pour que le journal des scans du back-office en
 * calcule la moyenne et le 95e centile en SQL. Le détail par modèle
 * (modèle, erreur, code HTTP, durée) est dans rawData.attempts.
 *
 * Un scan asynchrone naît PENDING, sans trace d'analyse ; le worker la
 * complète (complete()) avec exactement ce qu'un scan synchrone enregistre.
 */
#[ORM\Entity(repositoryClass: ScanRepository::class)]
#[ORM\HasLifecycleCallbacks]
#[ORM\Index(name: 'idx_scan_profile_created', columns: ['profile_id', 'created_at'])]
#[ORM\Index(name: 'idx_scan_kind_status', columns: ['kind', 'status'])]
#[ORM\Index(name: 'idx_scan_status_created', columns: ['status', 'created_at'])]
class Scan
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    /** CASCADE : une trace de scan n'intéresse que son auteur. */
    #[ORM\ManyToOne(targetEntity: Profile::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Profile $profile;

    /**
     * L'image scannée. Facultative (écart assumé avec le MDD) : un code-barres
     * lu en direct par la caméra ne laisse pas forcément d'image.
     */
    #[ORM\ManyToOne(targetEntity: Media::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Media $media;

    #[ORM\Column(length: 20, enumType: ScanKind::class)]
    private ScanKind $kind;

    /** La valeur lue : EAN, contenu du QR code. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $code = null;

    #[ORM\Column(length: 20, enumType: ScanStatus::class)]
    private ScanStatus $status;

    #[ORM\Column(length: 50, nullable: true)]
    private ?string $provider = null;

    /** @var array<string, mixed>|null la réponse brute du prestataire */
    #[ORM\Column(type: Types::JSON, nullable: true, options: ['jsonb' => true])]
    private ?array $rawData = null;

    /** Durée de l'analyse côté serveur, en millisecondes ; null pour un scan décodé dans l'app. */
    #[ORM\Column(nullable: true)]
    private ?int $durationMs = null;

    /** L'objet créé à partir du scan, s'il y en a un. Au plus un des deux. */
    #[ORM\ManyToOne(targetEntity: Item::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Item $resultingItem = null;

    #[ORM\ManyToOne(targetEntity: Garment::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Garment $resultingGarment = null;

    /** @param array<string, mixed>|null $rawData */
    public function __construct(
        Profile $profile,
        ScanKind $kind,
        ScanStatus $status,
        ?string $code = null,
        ?Media $media = null,
        ?string $provider = null,
        ?array $rawData = null,
        ?int $durationMs = null,
    ) {
        $this->id = Uuid::v7();
        $this->profile = $profile;
        $this->kind = $kind;
        $this->status = $status;
        $this->code = $code;
        $this->media = $media;
        $this->provider = $provider;
        $this->rawData = $rawData;
        $this->durationMs = $durationMs;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getProfile(): Profile
    {
        return $this->profile;
    }

    public function getMedia(): ?Media
    {
        return $this->media;
    }

    public function getKind(): ScanKind
    {
        return $this->kind;
    }

    public function getCode(): ?string
    {
        return $this->code;
    }

    public function getStatus(): ScanStatus
    {
        return $this->status;
    }

    public function getProvider(): ?string
    {
        return $this->provider;
    }

    /** @return array<string, mixed>|null */
    public function getRawData(): ?array
    {
        return $this->rawData;
    }

    public function getDurationMs(): ?int
    {
        return $this->durationMs;
    }

    public function getResultingItem(): ?Item
    {
        return $this->resultingItem;
    }

    public function getResultingGarment(): ?Garment
    {
        return $this->resultingGarment;
    }

    /**
     * Le worker a analysé la photo d'un scan asynchrone : même trace qu'un
     * scan synchrone (statut, fournisseur, réponse, durée).
     *
     * @param array<string, mixed> $rawData
     */
    public function complete(ScanStatus $status, string $provider, array $rawData, int $durationMs): static
    {
        if (ScanStatus::Pending !== $this->status) {
            throw new \LogicException('Ce scan est déjà analysé.');
        }
        if (ScanStatus::Pending === $status) {
            throw new \LogicException('Une analyse terminée n\'est plus en attente.');
        }
        $this->status = $status;
        $this->provider = $provider;
        $this->rawData = $rawData;
        $this->durationMs = $durationMs;

        return $this;
    }

    public function isPending(): bool
    {
        return ScanStatus::Pending === $this->status;
    }

    /** Relie le scan à ce qu'il a permis de créer. */
    public function resultedIn(Item|Garment $possession): static
    {
        if (ScanStatus::Failed === $this->status || ScanStatus::Pending === $this->status) {
            throw new \LogicException('Un scan échoué ou pas encore analysé n\'a rien créé.');
        }
        $this->resultingItem = $possession instanceof Item ? $possession : null;
        $this->resultingGarment = $possession instanceof Garment ? $possession : null;

        return $this;
    }
}
