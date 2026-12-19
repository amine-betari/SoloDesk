<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Company;
use App\Entity\SupplierInvoice;
use App\Form\SupplierInvoiceForm;
use App\Repository\PaginationService;
use App\Repository\SupplierInvoiceRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/supplier-invoices')]
final class SupplierInvoiceController extends AbstractController
{
    #[Route(name: 'app_supplier_invoice_index', methods: ['GET'])]
    public function index(
        Request $request,
        SupplierInvoiceRepository $repository,
        PaginationService $paginator
    ): Response {
        $company = $this->getSarlCompany();
        $page = max(1, $request->query->getInt('page', 1));
        $query = trim((string) $request->query->get('q', ''));
        $status = trim((string) $request->query->get('status', ''));

        $qb = $repository->createCompanyQueryBuilder($company);
        if ($query !== '') {
            $qb->andWhere('i.supplier LIKE :query OR i.invoiceNumber LIKE :query OR i.notes LIKE :query')
                ->setParameter('query', '%' . $query . '%');
        }
        if (in_array($status, SupplierInvoice::STATUSES, true)) {
            $qb->andWhere('i.paidAmount = 0 AND :status = :unpaid OR (i.paidAmount > 0 AND i.paidAmount < i.totalTtc AND :status = :partial) OR (i.paidAmount >= i.totalTtc AND :status = :paid)')
                ->setParameter('status', $status)
                ->setParameter('unpaid', SupplierInvoice::STATUS_UNPAID)
                ->setParameter('partial', SupplierInvoice::STATUS_PARTIALLY_PAID)
                ->setParameter('paid', SupplierInvoice::STATUS_PAID);
        } else {
            $status = '';
        }

        $allInvoices = (clone $qb)->getQuery()->getResult();
        /** @var array<string, array{ht: float, vat: float, ttc: float}> $totalsByCurrency */
        $totalsByCurrency = [];
        foreach ($allInvoices as $invoice) {
            \assert($invoice instanceof SupplierInvoice);
            $currency = $invoice->getCurrency();
            $totalsByCurrency[$currency] ??= ['ht' => 0.0, 'vat' => 0.0, 'ttc' => 0.0];
            $totalsByCurrency[$currency]['ht'] += (float) $invoice->getAmountHt();
            $totalsByCurrency[$currency]['vat'] += (float) $invoice->getVatAmount();
            $totalsByCurrency[$currency]['ttc'] += (float) $invoice->getTotalTtc();
        }

        return $this->render('supplier_invoice/index.html.twig', [
            'pagination' => $paginator->paginate($qb, $page, 30),
            'q' => $query,
            'status' => $status,
            'statuses' => SupplierInvoice::STATUSES,
            'totalsByCurrency' => $totalsByCurrency,
        ]);
    }

    #[Route('/new', name: 'app_supplier_invoice_new', methods: ['GET', 'POST'])]
    public function new(Request $request, EntityManagerInterface $entityManager): Response
    {
        $company = $this->getSarlCompany();
        $invoice = (new SupplierInvoice())->setCompany($company);
        $form = $this->createForm(SupplierInvoiceForm::class, $invoice);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->setCalculatedTotal($invoice);
            $this->storeAttachment($form->get('attachment')->getData(), $invoice);
            $entityManager->persist($invoice);
            $entityManager->flush();

            return $this->redirectToRoute('app_supplier_invoice_index', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('supplier_invoice/new.html.twig', [
            'invoice' => $invoice,
            'form' => $form,
        ]);
    }

    #[Route('/{id}', name: 'app_supplier_invoice_show', requirements: ['id' => '\\d+'], methods: ['GET'])]
    public function show(SupplierInvoice $invoice): Response
    {
        $this->denyAccessUnlessCompanyOwns($invoice);

        return $this->render('supplier_invoice/show.html.twig', ['invoice' => $invoice]);
    }

    #[Route('/{id}/edit', name: 'app_supplier_invoice_edit', requirements: ['id' => '\\d+'], methods: ['GET', 'POST'])]
    public function edit(Request $request, SupplierInvoice $invoice, EntityManagerInterface $entityManager): Response
    {
        $this->denyAccessUnlessCompanyOwns($invoice);
        $form = $this->createForm(SupplierInvoiceForm::class, $invoice);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->setCalculatedTotal($invoice);
            $this->storeAttachment($form->get('attachment')->getData(), $invoice);
            $invoice->setUpdatedAt(new \DateTimeImmutable());
            $entityManager->flush();

            return $this->redirectToRoute('app_supplier_invoice_index', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('supplier_invoice/edit.html.twig', [
            'invoice' => $invoice,
            'form' => $form,
        ]);
    }

    #[Route('/{id}', name: 'app_supplier_invoice_delete', requirements: ['id' => '\\d+'], methods: ['POST'])]
    public function delete(Request $request, SupplierInvoice $invoice, EntityManagerInterface $entityManager): Response
    {
        $this->denyAccessUnlessCompanyOwns($invoice);
        if ($this->isCsrfTokenValid('delete_supplier_invoice_' . $invoice->getId(), $request->getPayload()->getString('_token'))) {
            $entityManager->remove($invoice);
            $entityManager->flush();
        }

        return $this->redirectToRoute('app_supplier_invoice_index', [], Response::HTTP_SEE_OTHER);
    }

    private function getSarlCompany(): Company
    {
        $company = $this->getUser()?->getCompany();
        if (!$company || $company->getLegalForm() !== 'SARL_AU') {
            throw $this->createAccessDeniedException('Les factures fournisseurs sont disponibles pour les SARL.');
        }

        return $company;
    }

    private function denyAccessUnlessCompanyOwns(SupplierInvoice $invoice): void
    {
        $company = $this->getSarlCompany();
        if ($invoice->getCompany()?->getId() !== $company->getId()) {
            throw $this->createAccessDeniedException();
        }
    }

    private function setCalculatedTotal(SupplierInvoice $invoice): void
    {
        $total = (float) $invoice->getAmountHt() + (float) $invoice->getVatAmount();
        $invoice->setTotalTtc(number_format($total, 2, '.', ''));
    }

    private function storeAttachment(?UploadedFile $file, SupplierInvoice $invoice): void
    {
        if (!$file) {
            return;
        }

        $directory = (string) $this->getParameter('supplier_invoices_directory');
        if (!is_dir($directory)) {
            mkdir($directory, 0775, true);
        }

        $filename = bin2hex(random_bytes(16)) . '.pdf';
        $file->move($directory, $filename);
        $invoice->setAttachmentPath('uploads/supplier-invoices/' . $filename);
        $invoice->setAttachmentOriginalName($file->getClientOriginalName());
    }
}
