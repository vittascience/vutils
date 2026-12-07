<?php

namespace Utils\Entity;

use User\Entity\User;
use Doctrine\ORM\Mapping as ORM;

/**
 * @ORM\Entity
 * @ORM\Table(name="generative_assets_report",
 *     uniqueConstraints={@ORM\UniqueConstraint(name="uniq_ga_report_image_user", columns={"image_id", "user_id"})},
 *     indexes={
 *         @ORM\Index(name="idx_ga_report_user_created", columns={"user_id", "created_at"}),
 *         @ORM\Index(name="idx_ga_report_resolved", columns={"resolved_at"})
 *     }
 * )
 */
class GenerativeAssetsReport
{
    /**
     * @ORM\Id
     * @ORM\Column(type="integer")
     * @ORM\GeneratedValue
     */
    private $id;

    /**
     * @ORM\ManyToOne(targetEntity="Utils\Entity\GenerativeAssets")
     * @ORM\JoinColumn(name="image_id", referencedColumnName="id", onDelete="CASCADE", nullable=false)
     * @var GenerativeAssets
     */
    private $generativeAsset;

    /**
     * @ORM\ManyToOne(targetEntity="User\Entity\User")
     * @ORM\JoinColumn(name="user_id", referencedColumnName="id", onDelete="CASCADE", nullable=false)
     * @var User
     */
    private $user;

    /**
     * @ORM\Column(type="string", length=500)
     */
    private $reason;

    /**
     * @ORM\Column(type="datetime", name="created_at")
     */
    private $createdAt;

    /**
     * @ORM\Column(type="datetime", name="resolved_at", nullable=true)
     */
    private $resolvedAt;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getGenerativeAsset(): ?GenerativeAssets
    {
        return $this->generativeAsset;
    }

    public function setGenerativeAsset(GenerativeAssets $generativeAsset): self
    {
        $this->generativeAsset = $generativeAsset;
        return $this;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(User $user): self
    {
        $this->user = $user;
        return $this;
    }

    public function getReason(): ?string
    {
        return $this->reason;
    }

    public function setReason(string $reason): self
    {
        $this->reason = $reason;
        return $this;
    }

    public function getCreatedAt(): ?\DateTime
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTime $createdAt): self
    {
        $this->createdAt = $createdAt;
        return $this;
    }

    public function getResolvedAt(): ?\DateTime
    {
        return $this->resolvedAt;
    }

    public function setResolvedAt(?\DateTime $resolvedAt): self
    {
        $this->resolvedAt = $resolvedAt;
        return $this;
    }
}
