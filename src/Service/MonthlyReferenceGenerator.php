<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Company;
use App\Entity\Estimate;
use App\Entity\SalesDocument;
use Doctrine\ORM\EntityManagerInterface;

final class MonthlyReferenceGenerator
{
    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    public function nextEstimateReference(Company $company, ?\DateTimeImmutable $date = null): string
    {
        $date ??= new \DateTimeImmutable();
        $references = $this->entityManager->getRepository(Estimate::class)
            ->createQueryBuilder('estimate')
            ->select('estimate.estimateNumber')
            ->andWhere('estimate.company = :company')
            ->setParameter('company', $company)
            ->getQuery()
            ->getSingleColumnResult();

        return $this->nextReference($references, $date);
    }

    public function nextInvoiceReference(Company $company, ?\DateTimeImmutable $date = null): string
    {
        $date ??= new \DateTimeImmutable();
        $references = $this->entityManager->getRepository(SalesDocument::class)
            ->createQueryBuilder('document')
            ->select('document.reference')
            ->andWhere('document.company = :company')
            ->andWhere('document.type = :type')
            ->setParameter('company', $company)
            ->setParameter('type', SalesDocument::TYPE_INVOICE)
            ->getQuery()
            ->getSingleColumnResult();

        return $this->nextReference($references, $date);
    }

    /** @param list<string|null> $references */
    private function nextReference(array $references, \DateTimeImmutable $date): string
    {
        $monthYear = $date->format('my');
        $maximum = 0;

        foreach ($references as $reference) {
            if (!is_string($reference)) {
                continue;
            }

            if (preg_match('/^(\d+)\/(\d{4})$/', $reference, $matches) !== 1) {
                continue;
            }

            if ($matches[2] === $monthYear) {
                $maximum = max($maximum, (int) $matches[1]);
            }
        }

        return sprintf('%02d/%s', $maximum + 1, $monthYear);
    }
}
