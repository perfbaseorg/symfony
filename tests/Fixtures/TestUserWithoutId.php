<?php

declare(strict_types=1);

namespace Perfbase\Symfony\Tests\Fixtures;

use Symfony\Component\Security\Core\User\UserInterface;

/** It has the methods of every supported Symfony release. */
class TestUserWithoutId implements UserInterface
{
    /** @var non-empty-string */
    private string $identifier;

    /** @param non-empty-string $identifier */
    public function __construct(string $identifier)
    {
        $this->identifier = $identifier;
    }

    public function getUserIdentifier(): string
    {
        return $this->identifier;
    }

    public function getUsername(): string
    {
        return $this->identifier;
    }

    public function getRoles(): array
    {
        return ['ROLE_USER'];
    }

    public function getPassword(): ?string
    {
        return null;
    }

    public function getSalt(): ?string
    {
        return null;
    }

    public function eraseCredentials(): void
    {
    }
}
