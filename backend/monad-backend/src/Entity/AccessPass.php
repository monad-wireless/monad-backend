<?php

namespace App\Entity;

use App\Repository\AccessPassRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * One event that lets visitors in without an invitation (2026-12-09).
 *
 * A pass is what a printed event QR stands for. Scanning it in the app and confirming age and
 * consent mints an anonymous guest account (`users.access_pass_id` = this row). The pass decides
 * three things and nothing else:
 *
 * - WHEN: guests can be minted, and can use their accounts, only inside [validFrom, validTo).
 *   After `validTo` every request of a guest account is refused (AUTH_014). Nothing is deleted:
 *   the recordings stay under the guest's participant code, and `cohort` keeps them findable.
 * - HOW MANY: `maxAccounts` caps the guests one pass can mint (NULL = no cap).
 * - UNDER WHICH LABEL: `cohort` is copied onto every guest account (`users.cohort`).
 *
 * QUESTS (2026-12-10): `quests` lists what a guest of this pass may see and start. Empty = every
 * public quest, the 2026-12-09 behaviour. The list narrows, it never widens: an operator quest on
 * it stays hidden from guests. Rows point at the quest, so a rename keeps the scope.
 *
 * The code is the secret in the QR. It is long and random (`AccessPassCode::generate`), so a pass
 * cannot be guessed, and an operator can revoke a leaked one (`revokedAt`). Delete is disabled in
 * the admin, because `users.access_pass_id` is provenance for every guest it minted.
 */
#[ORM\Entity(repositoryClass: AccessPassRepository::class)]
#[ORM\Table(name: 'access_passes')]
class AccessPass
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    private Uuid $id;

    #[ORM\Column(length: 64, unique: true)]
    #[Assert\NotBlank]
    #[Assert\Regex(pattern: '/^[a-z0-9-]{8,64}$/', message: 'A pass code is 8 to 64 lowercase letters, digits or dashes.')]
    private string $code;

    /** Shown to the visitor before they join, e.g. "FIIT Open Day 2026". */
    #[ORM\Column(length: 120)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 120)]
    private string $label;

    /** Copied onto every guest account (`users.cohort`, 16 characters). */
    #[ORM\Column(length: 16)]
    #[Assert\NotBlank]
    #[Assert\Regex(pattern: '/^[a-z0-9-]{1,16}$/', message: 'A cohort is 1 to 16 lowercase letters, digits or dashes.')]
    private string $cohort;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $validFrom;

    #[ORM\Column(type: 'datetime_immutable')]
    #[Assert\GreaterThan(propertyPath: 'validFrom', message: 'The pass must end after it starts.')]
    private \DateTimeImmutable $validTo;

    #[ORM\Column(nullable: true)]
    #[Assert\Positive]
    private ?int $maxAccounts = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $revokedAt = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $note = null;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    /** @var Collection<int, Quest> */
    #[ORM\ManyToMany(targetEntity: Quest::class)]
    #[ORM\JoinTable(name: 'access_pass_quests')]
    #[ORM\JoinColumn(name: 'access_pass_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(name: 'quest_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    #[ORM\OrderBy(['name' => 'ASC'])]
    private Collection $quests;

    public function __construct(
        string $code,
        string $label,
        string $cohort,
        \DateTimeImmutable $validFrom,
        \DateTimeImmutable $validTo,
        ?int $maxAccounts = null,
    ) {
        $this->id = Uuid::v4();
        $this->code = $code;
        $this->label = $label;
        $this->cohort = $cohort;
        $this->validFrom = self::local($validFrom);
        $this->validTo = self::local($validTo);
        $this->maxAccounts = $maxAccounts;
        $this->createdAt = new \DateTimeImmutable();
        $this->quests = new ArrayCollection();
    }

    /** Whether a guest of this pass may see and start `$quest`. An empty list allows every quest. */
    public function allowsQuest(Quest $quest): bool
    {
        return $this->quests->isEmpty() || $this->quests->contains($quest);
    }

    /** @return Collection<int, Quest> */
    public function getQuests(): Collection
    {
        return $this->quests;
    }

    public function addQuest(Quest $quest): static
    {
        if (!$this->quests->contains($quest)) {
            $this->quests->add($quest);
        }

        return $this;
    }

    public function removeQuest(Quest $quest): static
    {
        $this->quests->removeElement($quest);

        return $this;
    }

    /**
     * The columns are TIMESTAMP WITHOUT TIME ZONE, and Doctrine writes an instant's wall time in
     * whatever zone the object carries, then reads it back in the PHP default zone. An instant given
     * as "07:00+01:00" on a UTC container would come back as 07:00 UTC, one hour late. Every
     * instant is therefore moved to the default zone before it is stored.
     */
    private static function local(\DateTimeImmutable $at): \DateTimeImmutable
    {
        return $at->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    /**
     * How long a guest account keeps working after `validTo`. Minting stops at `validTo`; use does
     * not, because a visitor who finishes at 17:50 still has a recording uploading, a seal and a
     * quest completion in flight at 18:00, and refusing them would lose the data the event was for.
     * A revoked pass has no grace: revocation is the emergency stop.
     */
    public const USE_GRACE = 'PT6H';

    /** Open = inside the window and not revoked. The rule for minting a guest. */
    public function isOpenAt(\DateTimeImmutable $now): bool
    {
        return $this->revokedAt === null && $now >= $this->validFrom && $now < $this->validTo;
    }

    /** Usable = not revoked, started, and before `validTo` + [USE_GRACE]. The rule for every request of a guest. */
    public function isUsableAt(\DateTimeImmutable $now): bool
    {
        return $this->revokedAt === null && $now >= $this->validFrom && $now < $this->usableUntil();
    }

    public function usableUntil(): \DateTimeImmutable
    {
        return $this->validTo->add(new \DateInterval(self::USE_GRACE));
    }

    /** `not_started`, `open`, `ended` or `revoked`: what the preview tells the visitor. */
    public function stateAt(\DateTimeImmutable $now): string
    {
        return match (true) {
            $this->revokedAt !== null => 'revoked',
            $now < $this->validFrom => 'not_started',
            $now >= $this->validTo => 'ended',
            default => 'open',
        };
    }

    public function revoke(): void
    {
        $this->revokedAt ??= new \DateTimeImmutable();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function setCode(string $code): static
    {
        $this->code = $code;

        return $this;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function setLabel(string $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function getCohort(): string
    {
        return $this->cohort;
    }

    public function setCohort(string $cohort): static
    {
        $this->cohort = $cohort;

        return $this;
    }

    public function getValidFrom(): \DateTimeImmutable
    {
        return $this->validFrom;
    }

    public function setValidFrom(\DateTimeImmutable $validFrom): static
    {
        $this->validFrom = self::local($validFrom);

        return $this;
    }

    public function getValidTo(): \DateTimeImmutable
    {
        return $this->validTo;
    }

    public function setValidTo(\DateTimeImmutable $validTo): static
    {
        $this->validTo = self::local($validTo);

        return $this;
    }

    public function getMaxAccounts(): ?int
    {
        return $this->maxAccounts;
    }

    public function setMaxAccounts(?int $maxAccounts): static
    {
        $this->maxAccounts = $maxAccounts;

        return $this;
    }

    public function getRevokedAt(): ?\DateTimeImmutable
    {
        return $this->revokedAt;
    }

    public function setRevokedAt(?\DateTimeImmutable $revokedAt): static
    {
        $this->revokedAt = $revokedAt === null ? null : self::local($revokedAt);

        return $this;
    }

    public function getNote(): ?string
    {
        return $this->note;
    }

    public function setNote(?string $note): static
    {
        $this->note = $note;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function __toString(): string
    {
        return $this->label;
    }
}
