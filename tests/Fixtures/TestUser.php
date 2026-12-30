<?php

declare(strict_types=1);

namespace Perfbase\Symfony\Tests\Fixtures;

/** A user as Doctrine loads it: with an id, and an e-mail address to log in with. */
class TestUser extends TestUserWithoutId
{
    /** @var mixed */
    private $id;

    /**
     * @param mixed $id The id, or an exception that getId() throws
     */
    public function __construct($id, string $identifier = 'jane@example.com')
    {
        parent::__construct($identifier);
        $this->id = $id;
    }

    /**
     * @return mixed
     */
    public function getId()
    {
        if ($this->id instanceof \Throwable) {
            throw $this->id;
        }

        return $this->id;
    }
}
