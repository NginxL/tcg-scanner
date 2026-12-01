<?php

declare(strict_types=1);

namespace App\User\Entity;

use App\Shared\TcgCard\Entity\TcgCard;
use App\User\Repository\UserRepository;
use App\User\ValueObject\Email;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: '`user`')]
#[ORM\UniqueConstraint(name: 'UNIQ_IDENTIFIER_EMAIL', fields: ['email'])]
// Uniqueness is enforced by the database only: a validator message would reveal which addresses have an account
// (see RegistrationController, which answers a duplicate registration like a fresh one).
class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: 'email', length: 180)]
    private ?Email $email = null;

    /**
     * @var list<string> The user roles
     */
    #[ORM\Column]
    private array $roles = [];

    /**
     * The hashed password
     */
    #[ORM\Column]
    private string $password = '';

    #[ORM\Column]
    private bool $isVerified = false;

    /**
     * @var Collection<int, TcgCard>
     */
    #[ORM\ManyToMany(targetEntity: TcgCard::class)]
    #[ORM\JoinTable(name: 'user_tcg_card')]
    private Collection $cards;

    public function __construct()
    {
        $this->cards = new ArrayCollection();
    }

    /**
     * Ensure the session doesn't contain actual password hashes by CRC32C-hashing them, as supported since Symfony 7.3.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        return [
            'id' => $this->id,
            'email' => $this->email?->value(),
            'roles' => $this->roles,
            'password' => hash('crc32c', $this->password),
            'isVerified' => $this->isVerified,
        ];
    }

    /**
     * @param array{id?: int, email?: string, roles?: list<string>, password?: string, isVerified?: bool} $data
     */
    public function __unserialize(array $data): void
    {
        $this->id = $data['id'] ?? null;
        $emailString = $data['email'] ?? '';
        $this->email = $emailString !== '' ? new Email($emailString) : null;
        $this->roles = $data['roles'] ?? [];
        $this->password = $data['password'] ?? '';
        $this->isVerified = $data['isVerified'] ?? false;
    }

    /**
     * @return Collection<int, TcgCard>
     */
    public function getCards(): Collection
    {
        return $this->cards;
    }

    public function addCard(TcgCard $card): static
    {
        if (! $this->cards->contains($card)) {
            $this->cards->add($card);
        }
        return $this;
    }

    public function removeCard(TcgCard $card): static
    {
        $this->cards->removeElement($card);
        return $this;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEmail(): ?Email
    {
        return $this->email;
    }

    public function setEmail(Email $email): static
    {
        $this->email = $email;

        return $this;
    }

    /**
     * A visual identifier that represents this user.
     *
     * @see UserInterface
     */
    public function getUserIdentifier(): string
    {
        \assert($this->email instanceof Email, 'User must have an email to be identified');

        return $this->email->value();
    }

    /**
     * @see UserInterface
     *
     * @return list<string>
     */
    public function getRoles(): array
    {
        $roles = $this->roles;
        // guarantee every user at least has ROLE_USER
        $roles[] = 'ROLE_USER';

        return array_values(array_unique($roles));
    }

    /**
     * @param list<string> $roles
     */
    public function setRoles(array $roles): static
    {
        $this->roles = $roles;

        return $this;
    }

    /**
     * @see PasswordAuthenticatedUserInterface
     */
    public function getPassword(): string
    {
        return $this->password;
    }

    public function setPassword(string $password): static
    {
        $this->password = $password;

        return $this;
    }

    public function isVerified(): bool
    {
        return $this->isVerified;
    }

    public function setIsVerified(bool $isVerified): static
    {
        $this->isVerified = $isVerified;

        return $this;
    }
}
