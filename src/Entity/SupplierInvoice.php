<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\SupplierInvoiceRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: SupplierInvoiceRepository::class)]
class SupplierInvoice
{
    public const STATUS_UNPAID = 'unpaid';
    public const STATUS_PARTIALLY_PAID = 'partially_paid';
    public const STATUS_PAID = 'paid';

    public const STATUSES = [
        self::STATUS_UNPAID,
        self::STATUS_PARTIALLY_PAID,
        self::STATUS_PAID,
    ];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?Company $company = null;

    #[ORM\Column(length: 255)]
    private string $supplier = '';

    #[ORM\Column(length: 100)]
    private string $invoiceNumber = '';

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $issueDate;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $dueDate = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 12, scale: 2)]
    private string $amountHt = '0.00';

    #[ORM\Column(type: Types::DECIMAL, precision: 12, scale: 2)]
    private string $vatAmount = '0.00';

    #[ORM\Column(type: Types::DECIMAL, precision: 12, scale: 2)]
    private string $totalTtc = '0.00';

    #[ORM\Column(length: 3)]
    private string $currency = 'MAD';

    #[ORM\Column(type: Types::DECIMAL, precision: 12, scale: 6, nullable: true)]
    private ?string $exchangeRateToMad = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 12, scale: 2)]
    private string $paidAmount = '0.00';

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $paidAt = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $attachmentPath = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $attachmentOriginalName = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $notes = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $updatedAt = null;

    public function __construct()
    {
        $now = new \DateTimeImmutable();
        $this->issueDate = $now;
        $this->createdAt = $now;
    }

    public function getId(): ?int { return $this->id; }
    public function getCompany(): ?Company { return $this->company; }
    public function setCompany(?Company $company): static { $this->company = $company; return $this; }
    public function getSupplier(): string { return $this->supplier; }
    public function setSupplier(string $supplier): static { $this->supplier = $supplier; return $this; }
    public function getInvoiceNumber(): string { return $this->invoiceNumber; }
    public function setInvoiceNumber(string $invoiceNumber): static { $this->invoiceNumber = $invoiceNumber; return $this; }
    public function getIssueDate(): \DateTimeImmutable { return $this->issueDate; }
    public function setIssueDate(\DateTimeImmutable $issueDate): static { $this->issueDate = $issueDate; return $this; }
    public function getDueDate(): ?\DateTimeImmutable { return $this->dueDate; }
    public function setDueDate(?\DateTimeImmutable $dueDate): static { $this->dueDate = $dueDate; return $this; }
    public function getAmountHt(): string { return $this->amountHt; }
    public function setAmountHt(string $amountHt): static { $this->amountHt = $amountHt; return $this; }
    public function getVatAmount(): string { return $this->vatAmount; }
    public function setVatAmount(string $vatAmount): static { $this->vatAmount = $vatAmount; return $this; }
    public function getTotalTtc(): string { return $this->totalTtc; }
    public function setTotalTtc(string $totalTtc): static { $this->totalTtc = $totalTtc; return $this; }
    public function getCurrency(): string { return $this->currency; }
    public function setCurrency(string $currency): static { $this->currency = $currency; return $this; }
    public function getExchangeRateToMad(): ?string { return $this->exchangeRateToMad; }
    public function setExchangeRateToMad(?string $exchangeRateToMad): static { $this->exchangeRateToMad = $exchangeRateToMad; return $this; }
    public function getPaidAmount(): string { return $this->paidAmount; }
    public function setPaidAmount(string $paidAmount): static { $this->paidAmount = $paidAmount; return $this; }
    public function getPaidAt(): ?\DateTimeImmutable { return $this->paidAt; }
    public function setPaidAt(?\DateTimeImmutable $paidAt): static { $this->paidAt = $paidAt; return $this; }
    public function getAttachmentPath(): ?string { return $this->attachmentPath; }
    public function setAttachmentPath(?string $attachmentPath): static { $this->attachmentPath = $attachmentPath; return $this; }
    public function getAttachmentOriginalName(): ?string { return $this->attachmentOriginalName; }
    public function setAttachmentOriginalName(?string $attachmentOriginalName): static { $this->attachmentOriginalName = $attachmentOriginalName; return $this; }
    public function getNotes(): ?string { return $this->notes; }
    public function setNotes(?string $notes): static { $this->notes = $notes; return $this; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getUpdatedAt(): ?\DateTimeImmutable { return $this->updatedAt; }
    public function setUpdatedAt(?\DateTimeImmutable $updatedAt): static { $this->updatedAt = $updatedAt; return $this; }

    public function getStatus(): string
    {
        $total = (float) $this->totalTtc;
        $paid = (float) $this->paidAmount;
        if ($total > 0 && $paid >= $total) {
            return self::STATUS_PAID;
        }
        if ($paid > 0) {
            return self::STATUS_PARTIALLY_PAID;
        }

        return self::STATUS_UNPAID;
    }
}
