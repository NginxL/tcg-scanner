<?php

declare(strict_types=1);

namespace App\User\Repository;

use App\User\Entity\User;
use App\User\ValueObject\Email;
use Doctrine\DBAL\LockMode;

interface UserRepositoryInterface
{
    public function find(mixed $id, LockMode|int|null $lockMode = null, ?int $lockVersion = null): ?object;

    public function findOneByEmail(Email $email): ?User;
}
