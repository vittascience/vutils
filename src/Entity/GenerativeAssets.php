<?php

namespace Utils\Entity;


use User\Entity\User;
use Doctrine\ORM\Mapping as ORM;


#[ORM\Table(name: 'generative_assets')]
#[ORM\Index(name: 'idx_generative_assets_duplicate_key', columns: ['duplicate_key'])]
#[ORM\Entity(repositoryClass: \Utils\Repository\GenerativeAssetsRepository::class)]
class GenerativeAssets implements \JsonSerializable
{

    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue]
    private $id;

    /**
     * @var User
     */
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', onDelete: 'CASCADE', nullable: true)]
    #[ORM\ManyToOne(targetEntity: \User\Entity\User::class)]
    private $user;

    /**
     * @var string
     */
    #[ORM\Column(name: 'name', type: 'string', length: 255, nullable: false)]
    private $name;

    /**
     * @var datetime
     */
    #[ORM\Column(name: 'created_at', type: 'datetime')]
    private $createdAt;

    /**
     * @var string
     */
    #[ORM\Column(name: 'prompt', type: 'text', length: 65535, nullable: false)]
    private $prompt;

    /**
     * @var string
     */
    #[ORM\Column(name: 'negative_prompt', type: 'text', length: 65535, nullable: false)]
    private $negativePrompt;

    /**
     * @var string
     */
    #[ORM\Column(name: 'lang', type: 'string', length: 20, nullable: true)]
    private $lang;

    /**
     * @var integer
     */
    #[ORM\Column(name: 'witdh', type: 'integer', length: 4, nullable: true)]
    private $width;

    /**
     * @var integer
     */
    #[ORM\Column(name: 'height', type: 'integer', length: 4, nullable: true)]
    private $height;

    /**
     * @var float
     */
    #[ORM\Column(name: 'cfg_scale', type: 'smallfloat', nullable: true)]
    private $cfgScale;

    /**
     * @var integer
     */
    #[ORM\Column(name: 'likes', type: 'integer', nullable: true)]
    private $likes;


    /**
     * @var boolean
     */
    #[ORM\Column(name: 'is_public', type: 'boolean', nullable: true)]
    private $isPublic;

    /**
     * @var string
     */
    #[ORM\Column(name: 'model_name', type: 'string', length: 255, nullable: false)]
    private $modelName;

    /**
     * @var boolean
     */
    #[ORM\Column(name: 'admin_review', type: 'boolean', nullable: true, options: ['default' => false])]
    private $adminReview;

    /**
     * @var string
     */
    #[ORM\Column(name: 'creation_steps', type: 'text', length: 65535, nullable: true)]
    private $creationSteps;

    /**
     * @var boolean
     */
    #[ORM\Column(name: 'is_competition', type: 'boolean', nullable: true, options: ['default' => false])]
    private $isCompetition;
    /**
     * @var integer
     */
    #[ORM\Column(name: 'score', type: 'integer', nullable: true)]
    private $score;

    /**
     * @var string
     */
    #[ORM\Column(name: 'time', type: 'text', length: 65535, nullable: true)]
    private $time;

    /** Empreinte calculée par MySQL (prompt et réglages) pour retrouver une génération identique. */
    #[ORM\Column(name: 'duplicate_key', type: 'string', length: 32, nullable: true, insertable: false, updatable: false, options: ['fixed' => true], columnDefinition: "CHAR(32) GENERATED ALWAYS AS (MD5(CONCAT_WS('|', prompt, COALESCE(negative_prompt, ''), COALESCE(model_name, ''), CAST(COALESCE(witdh, 0) AS CHAR), CAST(COALESCE(height, 0) AS CHAR), CAST(COALESCE(cfg_scale, 0) AS CHAR)))) STORED", generated: 'ALWAYS')]
    private $duplicateKey;

    /**
     * @return Integer
     */
    public function getId(): ?int
    {
        return $this->id;
    }

     /**
     * @return User
     */
    public function getUser(): ?User
    {
        return $this->user;
    }

    /**
     * @param User $user
     * @return User
     */
    public function setUser(?User $user): self
    {
        $this->user = $user;
        return $this;
    }

    /**
     * @return string
     */
    public function getName(): ?string
    {
        return $this->name;
    }

    /**
     * @param string $name
     * @return string
     */
    public function setName(string $name): self
    {
        $this->name = $name;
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

    public function getPrompt(): ?string
    {
        return $this->prompt;
    }

    public function setPrompt(string $prompt): self
    {
        $this->prompt = $prompt;
        return $this;
    }

    public function getNegativePrompt(): ?string
    {
        return $this->negativePrompt;
    }

    public function setNegativePrompt(string $negativePrompt): self
    {
        $this->negativePrompt = $negativePrompt;
        return $this;
    }

    public function getLang(): ?string
    {
        return $this->lang;
    }

    public function setLang(string $lang): self
    {
        $this->lang = $lang;
        return $this;
    }

    public function getWidth(): ?int
    {
        return $this->width;
    }

    public function setWidth(int $width): self
    {
        $this->width = $width;
        return $this;
    }

    public function getHeight(): ?int
    {
        return $this->height;
    }

    public function setHeight(int $height): self
    {
        $this->height = $height;
        return $this;
    }

    public function getCfgScale(): ?float
    {
        return $this->cfgScale;
    }

    public function setCfgScale(float $cfgScale): self
    {
        $this->cfgScale = $cfgScale;
        return $this;
    }

    public function getLikes(): ?int
    {
        return $this->likes;
    }

    public function setLikes(int $likes): self
    {
        $this->likes = $likes;
        return $this;
    }

    public function getIsPublic(): ?bool
    {
        return $this->isPublic;
    }

    public function setIsPublic(bool $isPublic): self
    {
        $this->isPublic = $isPublic;
        return $this;
    }

    public function getModelName(): ?string
    {
        return $this->modelName;
    }

    public function setModelName(string $modelName): self
    {
        $this->modelName = $modelName;
        return $this;
    }

    public function getAdminReview(): ?bool
    {
        return $this->adminReview;
    }

    public function setAdminReview(bool $adminReview): self
    {
        $this->adminReview = $adminReview;
        return $this;
    }

    public function getCreationSteps(): ?string
    {
        return $this->creationSteps;
    }

    public function setCreationSteps(string $creationSteps): self
    {
        $this->creationSteps = $creationSteps;
        return $this;
    }

    public function getIsCompetition(): ?bool
    {
        return $this->isCompetition;
    }

    public function setIsCompetition(bool $isCompetition): self
    {
        $this->isCompetition = $isCompetition;
        return $this;
    }
    
    public function getScore(): ?int
    {
        return $this->score;
    }

    public function setScore(?int $score): self
    {
        $this->score = $score;
        return $this;
    }

    public function getTime(): ?string
    {
        return $this->time;
    }

    public function setTime(?string $time): self
    {
        $this->time = $time;
        return $this;
    }
    
    public function jsonSerialize(): mixed
    {
        return [
            'id' => $this->id,
            'user' => $this->user,
            'imageName' => $this->name,
            'createdAt' => $this->createdAt,
            'prompt' => $this->prompt,
            'negativePrompt' => $this->negativePrompt,
            'lang' => $this->lang,
            'width' => $this->width,
            'height' => $this->height,
            'cfgScale' => $this->cfgScale,
            'likes' => $this->likes,
            'isPublic' => $this->isPublic,
            'modelName' => $this->modelName,
            'adminReview' => $this->adminReview,
            'creationSteps' => $this->creationSteps,
            'isCompetition' => $this->isCompetition,
            'score'=>$this->score,
            'time'=>$this->time
        ];
    }

    public static function jsonDeserialize($jsonDecoded)
    {
        $classInstance = new self();
        foreach ($jsonDecoded as $attributeName => $attributeValue) {
            $classInstance->{$attributeName} = $attributeValue;
        }
        return $classInstance;
    }
}
