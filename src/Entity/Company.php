<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\CompanyRepository;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\DBAL\Types\Types;

#[ORM\Entity(repositoryClass: CompanyRepository::class)]
class Company
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    private ?string $name = null;

    #[ORM\Column(length: 50, nullable: true)]
    private ?string $ice = null;

    #[ORM\Column(length: 50, nullable: true)]
    private ?string $fiscalId = null;

    #[ORM\Column(length: 50, nullable: true)]
    private ?string $taxProfessional = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $address = null;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $city = null;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $country = null;

    #[ORM\Column(length: 50, nullable: true)]
    private ?string $phone = null;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $email = null;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $bankRib = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $bankSwift = null;

    #[ORM\Column(length: 50, nullable: true)]
    private ?string $legalForm = null;

    #[ORM\Column(length: 50, nullable: true)]
    private ?string $rcNumber = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $logoPath = null;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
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

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeImmutable $createdAt): static
    {
        $this->createdAt = $createdAt;
        return $this;
    }

    public function getIce(): ?string
    {
        return $this->ice;
    }

    public function setIce(?string $ice): static
    {
        $this->ice = $ice;
        return $this;
    }

    public function getFiscalId(): ?string
    {
        return $this->fiscalId;
    }

    public function setFiscalId(?string $fiscalId): static
    {
        $this->fiscalId = $fiscalId;
        return $this;
    }

    public function getTaxProfessional(): ?string
    {
        return $this->taxProfessional;
    }

    public function setTaxProfessional(?string $taxProfessional): static
    {
        $this->taxProfessional = $taxProfessional;
        return $this;
    }

    public function getAddress(): ?string
    {
        return $this->address;
    }

    public function setAddress(?string $address): static
    {
        $this->address = $address;
        return $this;
    }

    public function getCity(): ?string
    {
        return $this->city;
    }

    public function setCity(?string $city): static
    {
        $this->city = $city;
        return $this;
    }

    public function getCountry(): ?string
    {
        return $this->country;
    }

    public function setCountry(?string $country): static
    {
        $this->country = $country;
        return $this;
    }

    public function getPhone(): ?string
    {
        return $this->phone;
    }

    public function setPhone(?string $phone): static
    {
        $this->phone = $phone;
        return $this;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(?string $email): static
    {
        $this->email = $email;
        return $this;
    }

    public function getBankRib(): ?string
    {
        return $this->bankRib;
    }

    public function setBankRib(?string $bankRib): static
    {
        $this->bankRib = $bankRib;
        return $this;
    }

    public function getBankSwift(): ?string
    {
        return $this->bankSwift;
    }

    public function setBankSwift(?string $bankSwift): static
    {
        $this->bankSwift = $bankSwift;
        return $this;
    }

    public function getLogoPath(): ?string
    {
        return $this->logoPath;
    }

    public function setLogoPath(?string $logoPath): static
    {
        $this->logoPath = $logoPath;
        return $this;
    }

    public function getLegalForm(): ?string
    {
        return $this->legalForm;
    }

    public function setLegalForm(?string $legalForm): static
    {
        $this->legalForm = $legalForm;
        return $this;
    }

    public function getRcNumber(): ?string
    {
        return $this->rcNumber;
    }

    public function setRcNumber(?string $rcNumber): static
    {
        $this->rcNumber = $rcNumber;
        return $this;
    }

    public function __toString(): string
    {
        return (string) $this->name;
    }
}
