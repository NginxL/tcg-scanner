<?php

namespace App\Shared\TcgCard\Entity;

use App\Shared\TcgCard\Repository\TcgGameRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: TcgGameRepository::class)]
#[ORM\UniqueConstraint(name: "unique_game", columns: ["name", "language"])]
class TcgGame
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    private ?string $name = null;

    #[ORM\Column(length: 6)]
    private ?string $language = null;

    /**
     * @var Collection<int, TcgSet>
     */
    #[ORM\OneToMany(targetEntity: TcgSet::class, mappedBy: 'tcgGame')]
    private Collection $sets;

    #[ORM\Column(length: 255)]
    private ?string $logo = null;

    public function __construct()
    {
        $this->sets = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getLanguage(): ?string
    {
        return $this->language;
    }

    public function setLanguage(string $language): static
    {
        $this->language = $language;

        return $this;
    }

    /**
     * @return Collection<int, TcgSet>
     */
    public function getSets(): Collection
    {
        return $this->sets;
    }

    public function addSet(TcgSet $set): static
    {
        if (!$this->sets->contains($set)) {
            $this->sets->add($set);
            $set->setTcgGame($this);
        }

        return $this;
    }

    public function removeSet(TcgSet $set): static
    {
        if ($this->sets->removeElement($set)) {
            // set the owning side to null (unless already changed)
            if ($set->getTcgGame() === $this) {
                $set->setTcgGame(null);
            }
        }

        return $this;
    }

    public function getLogo(): ?string
    {
        return $this->logo;
    }

    public function setLogo(string $logo): static
    {
        $this->logo = $logo;

        return $this;
    }
}
