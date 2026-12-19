<?php

namespace App\Repository;

use App\Constants\InvoiceStatus;
use App\Entity\Company;
use App\Entity\Project;
use App\Entity\SalesDocument;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SalesDocument>
 */
class SalesDocumentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SalesDocument::class);
    }

    public function countEstimatesByStatus(Company $company, ?\DateTimeInterface $startDate = null): array
    {
        $qb = $this->createQueryBuilder('s')
            ->select('s.status AS status, COUNT(s.id) AS total')
            ->where('s.type = :type')
            ->andWhere('s.company = :company')
            ->setParameter('type', SalesDocument::TYPE_ESTIMATE)
            ->setParameter('company', $company);

        if ($startDate) {
            $qb->andWhere('COALESCE(s.invoiceDate, s.createdAt) >= :start')
               ->setParameter('start', $startDate);
        }

        return $qb->groupBy('s.status')
            ->getQuery()
            ->getArrayResult();
    }

    public function countInvoicesByYearAndExternal(Company $company, ?\DateTimeInterface $startDate = null): array
    {
        $conn = $this->getEntityManager()->getConnection();
        $sql = <<<'SQL'
            SELECT
                YEAR(invoice_date) AS year,
                external_invoice AS external_flag,
                COUNT(id) AS total
            FROM sales_document
            WHERE type = :type
              AND company_id = :companyId
              AND invoice_date IS NOT NULL
              AND (:startDate IS NULL OR invoice_date >= :startDate)
            GROUP BY year, external_flag
            ORDER BY year ASC
            SQL;

        return $conn->fetchAllAssociative($sql, [
            'type' => SalesDocument::TYPE_INVOICE,
            'companyId' => $company->getId(),
            'startDate' => $startDate ? $startDate->format('Y-m-d H:i:s') : null,
        ]);
    }

    /**
     * @return SalesDocument[]
     */
    public function findInvoicesForBillingComparison(
        Company $company,
        \DateTimeInterface $startDate,
        \DateTimeInterface $endDate
    ): array {
        return $this->createQueryBuilder('s')
            ->addSelect('items', 'client', 'project', 'estimate')
            ->leftJoin('s.salesDocumentItems', 'items')
            ->leftJoin('s.client', 'client')
            ->leftJoin('s.project', 'project')
            ->leftJoin('s.estimate', 'estimate')
            ->andWhere('s.company = :company')
            ->andWhere('s.type = :type')
            ->andWhere('s.status != :cancelledStatus')
            ->andWhere('s.invoiceDate >= :startDate')
            ->andWhere('s.invoiceDate < :endDate')
            ->setParameter('company', $company)
            ->setParameter('type', SalesDocument::TYPE_INVOICE)
            ->setParameter('cancelledStatus', InvoiceStatus::CANCELLED)
            ->setParameter('startDate', $startDate)
            ->setParameter('endDate', $endDate)
            ->orderBy('s.invoiceDate', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return SalesDocument[]
     */
    public function findInvoicesIssuedBetweenWithOutstandingBalance(
        Company $company,
        \DateTimeInterface $startDate,
        \DateTimeInterface $endDate
    ): array {
        return $this->createQueryBuilder('s')
            ->addSelect('items', 'payments', 'client', 'project', 'estimate')
            ->leftJoin('s.salesDocumentItems', 'items')
            ->leftJoin('s.payments', 'payments')
            ->leftJoin('s.client', 'client')
            ->leftJoin('s.project', 'project')
            ->leftJoin('s.estimate', 'estimate')
            ->andWhere('s.company = :company')
            ->andWhere('s.type = :type')
            ->andWhere('s.status IN (:statuses)')
            ->andWhere('s.invoiceDate >= :startDate')
            ->andWhere('s.invoiceDate < :endDate')
            ->setParameter('company', $company)
            ->setParameter('type', SalesDocument::TYPE_INVOICE)
            ->setParameter('statuses', [InvoiceStatus::SENT, InvoiceStatus::PARTIALLY_PAID])
            ->setParameter('startDate', $startDate)
            ->setParameter('endDate', $endDate)
            ->orderBy('s.invoiceDate', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return SalesDocument[]
     */
    public function findInvoicesForVatReport(
        Company $company,
        \DateTimeInterface $startDate,
        \DateTimeInterface $endDate
    ): array {
        return $this->createQueryBuilder('s')
            ->addSelect('items')
            ->leftJoin('s.salesDocumentItems', 'items')
            ->andWhere('s.company = :company')
            ->andWhere('s.type = :type')
            ->andWhere('s.status IN (:statuses)')
            ->andWhere('COALESCE(s.invoiceDate, s.createdAt) >= :startDate')
            ->andWhere('COALESCE(s.invoiceDate, s.createdAt) < :endDate')
            ->setParameter('company', $company)
            ->setParameter('type', SalesDocument::TYPE_INVOICE)
            ->setParameter('statuses', [
                InvoiceStatus::SENT,
                InvoiceStatus::PARTIALLY_PAID,
                InvoiceStatus::PAID,
            ])
            ->setParameter('startDate', $startDate)
            ->setParameter('endDate', $endDate)
            ->orderBy('s.invoiceDate', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return SalesDocument[]
     */
    public function findSentEstimatesIssuedBefore(Company $company, \DateTimeInterface $cutoffDate): array
    {
        return $this->createQueryBuilder('s')
            ->addSelect('client', 'estimate')
            ->leftJoin('s.client', 'client')
            ->leftJoin('s.estimate', 'estimate')
            ->andWhere('s.company = :company')
            ->andWhere('s.type = :type')
            ->andWhere('s.status = :status')
            ->andWhere('s.invoiceDate IS NOT NULL')
            ->andWhere('s.invoiceDate <= :cutoffDate')
            ->setParameter('company', $company)
            ->setParameter('type', SalesDocument::TYPE_ESTIMATE)
            ->setParameter('status', 'sent')
            ->setParameter('cutoffDate', $cutoffDate)
            ->orderBy('s.invoiceDate', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return SalesDocument[]
     */
    public function findOverdueInvoices(
        Company $company,
        \DateTimeInterface $overdueBefore,
        ?Project $project = null
    ): array {
        $qb = $this->createQueryBuilder('s')
            ->andWhere('s.company = :company')
            ->andWhere('s.type = :type')
            ->andWhere('s.invoiceDate IS NOT NULL')
            ->andWhere('s.invoiceDate < :overdueBefore')
            ->andWhere('s.status IN (:overdueStatuses)')
            ->setParameter('company', $company)
            ->setParameter('type', SalesDocument::TYPE_INVOICE)
            ->setParameter('overdueBefore', $overdueBefore)
            ->setParameter('overdueStatuses', [
                InvoiceStatus::SENT,
                InvoiceStatus::PARTIALLY_PAID,
            ])
            ->orderBy('s.invoiceDate', 'ASC');

        if ($project) {
            $qb->andWhere('s.project = :project')
                ->setParameter('project', $project);
        }

        return $qb->getQuery()->getResult();
    }

    //    /**
    //     * @return SalesDocument[] Returns an array of SalesDocument objects
    //     */
    //    public function findByExampleField($value): array
    //    {
    //        return $this->createQueryBuilder('s')
    //            ->andWhere('s.exampleField = :val')
    //            ->setParameter('val', $value)
    //            ->orderBy('s.id', 'ASC')
    //            ->setMaxResults(10)
    //            ->getQuery()
    //            ->getResult()
    //        ;
    //    }

    //    public function findOneBySomeField($value): ?SalesDocument
    //    {
    //        return $this->createQueryBuilder('s')
    //            ->andWhere('s.exampleField = :val')
    //            ->setParameter('val', $value)
    //            ->getQuery()
    //            ->getOneOrNullResult()
    //        ;
    //    }
}
