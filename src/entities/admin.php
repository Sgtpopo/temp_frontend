<?php

class Admin {
    private string $name;
    private string $password;
    private string $role;

    public function __construct(
        string $name,
        string $password,
        string $role = 'admin'
    ) {
        $this->name = $name;
        $this->password = $password;
        $this->role = $role;
    }

    public function getName(): string {
        return $this->name;
    }

    public function getPassword(): string {
        return $this->password;
    }

    public function getRole(): string {
        return $this->role;
    }
}
