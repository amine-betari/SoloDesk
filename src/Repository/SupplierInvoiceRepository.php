<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Company;
use App\Entity\SupplierInvoice;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class SupplierInvoiceRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SupplierInvoice::class);
    }

    public function createCompanyQueryBuilder(Company $company): \Doctrine\ORM\QueryBuilder
    {
        return $this->createQueryBuilder('i')
            ->andWhere('i.company = :company')
            ->setParameter('company', $company)
            ->orderBy('i.issueDate', 'DESC')
            ->addOrderBy('i.id', 'DESC');
    }
}
