<?php

class User {
    private string $full_name;
    private string $student_number;
    private ?string $email;
    private ?string $phone_number;
    private string $default_contact_pref;
    private string $password;

    public function __construct(
        string $full_name,
        string $student_number,
        ?string $email,
        ?string $phone_number,
        string $default_contact_pref,
        string $password
    ) {
        $this->full_name = $full_name;
        $this->student_number = $student_number;
        $this->email = $email;
        $this->phone_number = $phone_number;
        $this->default_contact_pref = $default_contact_pref;
        $this->password = $password;
    }

    public function getFullName(): string {
        return $this->full_name;
    }

    public function getStudentNumber(): string {
        return $this->student_number;
    }

    public function getEmail(): ?string {
        return $this->email;
    }

    public function getPhoneNumber(): ?string {
        return $this->phone_number;
    }

    public function getDefaultContactPreference(): string {
        return $this->default_contact_pref;
    }

    public function getPassword(): string {
        return $this->password;
    }
}
