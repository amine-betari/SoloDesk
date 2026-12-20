<?php

namespace App\Controller;

use App\Entity\Estimate;
use App\Entity\Project;
use App\Entity\SalesDocument;
use App\Form\SalesDocumentForm;
use App\Repository\PaginationService;
use App\Helper\ToolsHelper;
use App\Repository\SalesDocumentRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;

use App\Form\Search\SalesDocumentFilterForm;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Dompdf\Dompdf;
use Dompdf\Options;
use App\Services\FilterService;
use PhpOffice\PhpWord\TemplateProcessor;
use App\Entity\DocumentTemplate;
use App\Service\CompanySettings;
use App\Service\SalesDocumentDuplicator;
use App\Service\SalesDocumentInvoiceProgress;
use App\Service\MonthlyReferenceGenerator;
use App\Service\AmountInWords;

#[Route('/sales/document')]
final class SalesDocumentController extends AbstractController
{
    public function __construct(
        protected ToolsHelper $toolsHelper,
        protected EntityManagerInterface $entityManager,
        private readonly MonthlyReferenceGenerator $referenceGenerator
    ) {

    }
    #[Route(name: 'app_sales_document_index')]
    public function index(
        SalesDocumentRepository $salesDocumentRepository,
        Request $request,
        PaginationService $paginator,
        FilterService $filterService,
        CompanySettings $settings,
        SalesDocumentInvoiceProgress $invoiceProgress
    ): Response
    {
        $page = max(1, $request->query->getInt('page', 1));
        $limit = 30;
        $session = $request->getSession();
        $documentType = $request->query->get('document_type');
        if (!in_array($documentType, [SalesDocument::TYPE_ESTIMATE, SalesDocument::TYPE_INVOICE], true)) {
            $documentType = null;
        }

        if ($documentType !== null) {
            $storedFilters = $session->get('document_sales_filter', []);
            $storedFilters['type'] = $documentType;
            $session->set('document_sales_filter', $storedFilters);
        }

        // Search Form
        $filterForm = $this->createForm(SalesDocumentFilterForm::class);
        // Search Form

        $company = $this->getUser()?->getCompany();
        if (!$company) {
            throw $this->createAccessDeniedException('Aucune entreprise associée à cet utilisateur.');
        }

        $activityStartDate = $settings->getDate($company, CompanySettings::KEY_ACTIVITY_START_DATE, new \DateTimeImmutable('2017-01-01'));

        $qb = $salesDocumentRepository->createQueryBuilder('s')
            ->andWhere('s.company = :company')
            ->andWhere('COALESCE(s.invoiceDate, s.createdAt) >= :start')
            ->setParameter('company', $company)
            ->setParameter('start', $activityStartDate)
            ->orderBy('s.invoiceDate', 'DESC');

        // Handle Generic
        $filterForm = $filterService->handle(
            $request,
            $qb,
            $filterForm,
            $session,
            'document_sales_filter',
            'app_sales_document_index'
        );

        // Redirection si reset
        if ($filterForm->isSubmitted() && $filterForm->get('reset')->isClicked()) {
            return $this->redirectToRoute('app_sales_document_index', $documentType ? ['document_type' => $documentType] : []);
        }

        if ($documentType !== null) {
            $qb->andWhere('s.type = :documentType')
                ->setParameter('documentType', $documentType);
        }

        $pagination = $paginator->paginate($qb, $page, $limit);
        $invoiceProgressByDocumentId = [];
        foreach ($pagination['items'] as $document) {
            if ($document->isEstimate() && $document->getStatus() === 'accepted' && $document->getEstimate() !== null) {
                $invoiceProgressByDocumentId[$document->getId()] = $invoiceProgress->getProgress($document);
            }
        }

        $overdueDays = $settings->getInt($company, CompanySettings::KEY_OVERDUE_DAYS, 45);
        $overdueBefore = (new \DateTimeImmutable('now'))->modify(sprintf('-%d days', $overdueDays));
        $overdueInvoices = $salesDocumentRepository->findOverdueInvoices($company, $overdueBefore);

        return $this->render('sales_document/index.html.twig', [
            'pagination' => $pagination,
            'filterForm' => $filterForm->createView(), // on envoie le form à la vu
            'overdueInvoices' => $overdueInvoices,
            'overdueDays' => $overdueDays,
            'invoiceProgressByDocumentId' => $invoiceProgressByDocumentId,
            'documentType' => $documentType,
        ]);
    }

    #[Route('/new', name: 'app_sales_document_new', methods: ['GET', 'POST'])]
    public function new(Request $request, EntityManagerInterface $entityManager): Response
    {
        $salesDocument = new SalesDocument();
        $company = $this->getUser()?->getCompany();
        if ($company) {
            $salesDocument->setCompany($company);
        }

        $form = $this->createForm(SalesDocumentForm::class, $salesDocument);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {

            if ($salesDocument->getVatRate() > 0) {
                $salesDocument->setTaxApplied(true);
            } else {
                $salesDocument->setTaxApplied(false);
            }

            $entityManager->persist($salesDocument);
            $entityManager->flush();

            return $this->redirectToRoute('app_sales_document_show', [
                'id' => $salesDocument->getId(),
                'created' => 1,
            ], Response::HTTP_SEE_OTHER);
        }

        return $this->render('sales_document/new.html.twig', [
            'sales_document' => $salesDocument,
            'form' => $form,
        ]);
    }

    #[Route('/{id}', name: 'app_sales_document_show', methods: ['GET'])]
    public function show(SalesDocument $salesDocument, SalesDocumentInvoiceProgress $invoiceProgress): Response
    {
        $company = $this->getUser()?->getCompany();
        if (!$company || $salesDocument->getCompany()?->getId() !== $company->getId()) {
            throw $this->createAccessDeniedException('Accès refusé.');
        }
        return $this->render('sales_document/show.html.twig', [
            'sales_document' => $salesDocument,
            'invoice_progress' => $salesDocument->isEstimate() ? $invoiceProgress->getProgress($salesDocument) : null,
        ]);
    }

    #[Route('/{id}/preview', name: 'app_sales_document_preview', methods: ['GET'])]
    public function preview(SalesDocument $salesDocument, AmountInWords $amountInWords): Response
    {
        $this->assertSalesDocumentCompany($salesDocument);

        return new Response($this->renderSalesDocumentHtml(
            $salesDocument,
            $amountInWords,
            true,
            $this->getLogoDataUri($salesDocument)
        ));
    }

    #[Route('/{id}/edit', name: 'app_sales_document_edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, SalesDocument $salesDocument, EntityManagerInterface $entityManager): Response
    {
        $company = $this->getUser()?->getCompany();
        if (!$company || $salesDocument->getCompany()?->getId() !== $company->getId()) {
            throw $this->createAccessDeniedException('Accès refusé.');
        }
        $form = $this->createForm(SalesDocumentForm::class, $salesDocument);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            // Mettre à jour la date de modification
            $salesDocument->setModifiedAt(new \DateTimeImmutable());
            if ($salesDocument->getVatRate() > 0) {
                $salesDocument->setTaxApplied(true);
            } else {
                $salesDocument->setTaxApplied(false);
            }

            $entityManager->flush();

            return $this->redirectToRoute('app_sales_document_index', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('sales_document/edit.html.twig', [
            'sales_document' => $salesDocument,
            'salesDocument' => $salesDocument,
            'form' => $form,
        ]);
    }

    #[Route('/{id}', name: 'app_sales_document_delete', methods: ['POST'])]
    public function delete(Request $request, SalesDocument $salesDocument, EntityManagerInterface $entityManager): Response
    {
        $company = $this->getUser()?->getCompany();
        if (!$company || $salesDocument->getCompany()?->getId() !== $company->getId()) {
            throw $this->createAccessDeniedException('Accès refusé.');
        }
        if (!$salesDocument->getPayments()->isEmpty()) {
            $this->addFlash('error', 'Impossible de supprimer : des paiements existent.');
            return $this->redirectToRoute('app_sales_document_show', ['id' => $salesDocument->getId()]);
        }

        if ($this->isCsrfTokenValid('delete'.$salesDocument->getId(), $request->getPayload()->getString('_token'))) {
            $entityManager->remove($salesDocument);
            $entityManager->flush();
        }

        return $this->redirectToRoute('app_sales_document_index', [], Response::HTTP_SEE_OTHER);
    }

    #[Route('/{id}/duplicate', name: 'app_sales_document_duplicate', methods: ['POST'])]
    public function duplicate(
        Request $request,
        SalesDocument $salesDocument,
        SalesDocumentDuplicator $duplicator
    ): Response
    {
        $company = $this->getUser()?->getCompany();
        if (!$company || $salesDocument->getCompany()?->getId() !== $company->getId()) {
            throw $this->createAccessDeniedException('Accès refusé.');
        }

        if (!$salesDocument->isEstimate()) {
            throw $this->createNotFoundException('Ce document n’est pas un devis.');
        }

        if (!$this->isCsrfTokenValid('duplicate'.$salesDocument->getId(), $request->getPayload()->getString('_token'))) {
            $this->addFlash('error', 'Jeton CSRF invalide.');

            return $this->redirectToRoute('app_sales_document_show', ['id' => $salesDocument->getId()]);
        }

        $duplicate = $duplicator->duplicateEstimate($salesDocument, null, $this->referenceGenerator);
        $this->entityManager->persist($duplicate);
        $this->entityManager->flush();

        return $this->redirectToRoute('app_sales_document_edit', ['id' => $duplicate->getId()]);
    }


    #[Route('/sales-document/new', name: 'app_sales_document_new')]
    public function generateQuote(Request $request, EntityManagerInterface $em): Response
    {
        $salesDocument = new SalesDocument();
        $company = $this->getUser()?->getCompany();
        if (!$company) {
            throw $this->createAccessDeniedException('Aucune entreprise associée à cet utilisateur.');
        }

        $estimateId = $request->query->get('estimateId');
        $projectId = $request->query->get('projectId');

        if ($estimateId) {
            $estimate = $em->getRepository(Estimate::class)->findOneBy(['id' => $estimateId, 'company' => $company]);
            if ($estimate) {
                $salesDocument->setEstimate($estimate);
                $salesDocument->setType("estimate");
                $salesDocument->setReference($estimate->getEstimateNumber());
                $this->applyVatFromRate($salesDocument, $estimate->getVatRate());
                $salesDocument->setStatus($estimate->getStatus());
                $salesDocument->setInvoiceDate($estimate->getStartDate());

            }
        } elseif ($projectId) {
            $project = $em->getRepository(Project::class)->findOneBy(['id' => $projectId, 'company' => $company]);
            if ($project) {
                $salesDocument->setProject($project);
                $salesDocument->setType("invoice");
                $salesDocument->setReference($this->referenceGenerator->nextInvoiceReference($company));
                $this->applyVatFromRate($salesDocument, $project->getVatRate());
            }
        } else {
            $salesDocument->setType("invoice");
            $salesDocument->setReference($this->referenceGenerator->nextInvoiceReference($company));
            // Display les deux champs dans le formulaire (TVA ou non and Taux TVA) car tu dépend plus de projets mais il s'agit d'une facture directe
            $this->applyVatFromRate($salesDocument, 0.0);
            $salesDocument->setCompany($company);
        }

        $form = $this->createForm(SalesDocumentForm::class, $salesDocument);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $em->persist($salesDocument);
            $em->flush();

            return $this->redirectToRoute('app_sales_document_show', [
                'id' => $salesDocument->getId(),
                'created' => 1,
            ]);
        }

        return $this->render('sales_document/new.html.twig', [
            'form' => $form,
            'salesDocument' => $salesDocument
        ]);
    }


    #[Route('/sales-document/{id}/word', name: 'app_sales_document_generate_word')]
    public function generateWord(SalesDocument $salesDocument): Response
    {
        $this->assertSalesDocumentCompany($salesDocument);

        $templatePath = $this->getWordTemplatePath($salesDocument);
        if ($templatePath) {
            $template = new TemplateProcessor($templatePath);
            $data = $this->buildTemplateData($salesDocument);

            $logoRelativePath = $data['scalar']['company_logo'] ?? '';
            $logoAbsolutePath = null;
            if ($logoRelativePath) {
                $publicDir = $this->getParameter('kernel.project_dir') . '/public';
                $candidate = $publicDir . '/' . ltrim($logoRelativePath, '/');
                if (is_file($candidate)) {
                    $logoAbsolutePath = $candidate;
                }
            }

            foreach ($data['scalar'] as $key => $value) {
                if ($key === 'company_logo') {
                    if ($logoAbsolutePath) {
                        $template->setImageValue('company_logo', [
                            'path' => $logoAbsolutePath,
                            'width' => 140,
                            'height' => 60,
                            'ratio' => true,
                        ]);
                    } else {
                        $template->setValue('company_logo', '');
                    }
                    continue;
                }
                $template->setValue($key, $value);
            }

            $items = $data['items'];
            if (count($items) > 0) {
                $template->cloneRow('item_description', count($items));
                foreach ($items as $i => $item) {
                    $index = $i + 1;
                    $template->setValue("item_description#{$index}", $item['description']);
                    $template->setValue("item_qty#{$index}", $item['quantity']);
                    $template->setValue("item_unit_price#{$index}", $item['unit_price']);
                    $template->setValue("item_total#{$index}", $item['total']);
                }
            }

            $safeReference = $this->sanitizeFilename((string) $salesDocument->getReference());
            $fileName = ($salesDocument->isEstimate() ? 'devis-' : 'facture-') . $safeReference . '.docx';
            $tempFile = tempnam(sys_get_temp_dir(), 'docx_');
            $template->saveAs($tempFile);

            return $this->file($tempFile, $fileName, ResponseHeaderBag::DISPOSITION_INLINE);
        }

        // fallback simple si aucun modèle Word
        $phpWord = new PhpWord();
        $section = $phpWord->addSection();

        $currency = $salesDocument->getEstimate()?->getCurrency()
            ?? $salesDocument->getProject()?->getCurrency()
            ?? 'EUR';

        $client = $salesDocument->getEstimate()?->getClient()
            ?? $salesDocument->getProject()?->getClient();


        $section->addTitle("Devis : " . $salesDocument->getReference(), 1);
        $section->addText( "Date : " . $salesDocument->getCreatedAt()->format('d/m/Y'));
        $section->addText( "Client : " . ($client ? $client->getName() : ''));

        $section->addTextBreak(1);
        $section->addText("Lignes d'article :", ['bold' => true]);

        $table = $section->addTable(['borderSize' => 6, 'borderColor' => '999999']);
        $table->addRow();
        $table->addCell(3000)->addText("Article");
        $table->addCell(2000)->addText("Quantité");
        $table->addCell(2000)->addText("Prix Unitaire");
        $table->addCell(2000)->addText("Total");

        foreach ($salesDocument->getSalesDocumentItems() as $item) {
            $table->addRow();
            $table->addCell(3000)->addText($item->getDescription());
            $table->addCell(2000)->addText($item->getQuantity());
            $table->addCell(2000)->addText($this->toolsHelper->formatCurrency($item->getUnitPrice(), $currency));
            $total = $item->getQuantity() * $item->getUnitPrice();
            $table->addCell(2000)->addText($this->toolsHelper->formatCurrency($total, $currency));
        }

        $section->addTextBreak(1);
        $section->addText("Total : " . number_format($salesDocument->getTotalTTC(), 2, ',', ' ') . ' €', ['bold' => true]);

        $safeReference = $this->sanitizeFilename((string) $salesDocument->getReference());
        $fileName = ($salesDocument->isEstimate() ? 'devis-' : 'facture-') . $safeReference . '.docx';

        $tempFile = tempnam(sys_get_temp_dir(), $fileName);
        IOFactory::createWriter($phpWord, 'Word2007')->save($tempFile);

        return $this->file($tempFile, $fileName, ResponseHeaderBag::DISPOSITION_INLINE);
    }

    #[Route('/sales-document/{id}/excel', name: 'app_sales_document_generate_excel')]
    public function generateExcel(SalesDocument $salesDocument): Response
    {
        $this->assertSalesDocumentCompany($salesDocument);

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle("Devis");

        $currency = $salesDocument->getEstimate()?->getCurrency()
            ?? $salesDocument->getProject()?->getCurrency()
            ?? 'EUR';

        $client = $salesDocument->getEstimate()?->getClient()
            ?? $salesDocument->getProject()?->getClient();

        $sheet->setCellValue('A1', 'Article');
        $sheet->setCellValue('B1', 'Quantité');
        $sheet->setCellValue('C1', 'Prix Unitaire (€)');
        $sheet->setCellValue('D1', 'Total (€)');

        $row = 2;
        foreach ($salesDocument->getSalesDocumentItems() as $item) {
            $sheet->setCellValue("A$row", $item->getDescription());
            $sheet->setCellValue("B$row", $item->getQuantity());
            $sheet->setCellValue("C$row", $this->toolsHelper->formatCurrency($item->getUnitPrice(), $currency));
            $sheet->setCellValue("D$row", $this->toolsHelper->formatCurrency($item->getQuantity() * $item->getUnitPrice(), $currency));
            $row++;
        }

        $sheet->setCellValue("C$row", "TOTAL");
        $sheet->setCellValue("D$row", $salesDocument->getTotalTTC());

        $writer = new Xlsx($spreadsheet);
        $tempFile = tempnam(sys_get_temp_dir(), 'excel');
        $writer->save($tempFile);

        return new BinaryFileResponse($tempFile, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="devis_' . $salesDocument->getReference() . '.xlsx"',
        ]);
    }

    #[Route('/sales-document/{id}/pdf', name: 'app_sales_document_generate_pdf')]
    public function generatePdf(SalesDocument $salesDocument, AmountInWords $amountInWords): Response
    {
        $this->assertSalesDocumentCompany($salesDocument);

        // 1. Configure Dompdf
        $pdfOptions = new Options();
        $pdfOptions->set('defaultFont', 'Helvetica');

        $dompdf = new Dompdf($pdfOptions);

        $html = $this->renderSalesDocumentHtml(
            $salesDocument,
            $amountInWords,
            false,
            $this->getLogoDataUri($salesDocument)
        );

        // 3. Charger le HTML
        $dompdf->loadHtml($html);

        // 4. Format A4 et orientation portrait
        $dompdf->setPaper('A4', 'portrait');

        // 5. Générer le PDF
        $dompdf->render();

        // 6. Envoyer en téléchargement
        return new Response(
            $dompdf->output(),
            200,
            [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="' . $this->safeDocumentFilename($salesDocument) . '.pdf"',
            ]
        );
    }

    private function renderSalesDocumentHtml(
        SalesDocument $salesDocument,
        AmountInWords $amountInWords,
        bool $preview,
        ?string $logoDataUri = null
    ): string {
        $currency = $salesDocument->getResolvedCurrency('EUR');

        return $this->renderView('sales_document/pdf.html.twig', [
            'salesDocument' => $salesDocument,
            'logoDataUri' => $logoDataUri,
            'amountInWords' => $amountInWords->french((float) $salesDocument->getTotalTTC(), $currency),
            'preview' => $preview,
        ]);
    }

    private function safeDocumentFilename(SalesDocument $salesDocument): string
    {
        $reference = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $salesDocument->getReference());

        return ($salesDocument->isEstimate() ? 'devis-' : 'facture-') . trim((string) $reference, '-');
    }

    private function getLogoDataUri(SalesDocument $salesDocument): ?string
    {
        $company = $salesDocument->getCompany();
        if (!$company || !$company->getLogoPath()) {
            return null;
        }

        $logoFile = $this->getParameter('kernel.project_dir') . '/public/' . $company->getLogoPath();
        if (!is_file($logoFile)) {
            return null;
        }

        $mime = @mime_content_type($logoFile) ?: 'image/png';

        return 'data:' . $mime . ';base64,' . base64_encode((string) file_get_contents($logoFile));
    }


    #[Route('/invoice/new', name: 'app_invoice_new')]
    public function createInvoice(Request $request, EntityManagerInterface $em): Response
    {
        $invoice = $this->createInvoiceBase();
        $company = $this->getUser()?->getCompany();
        if (!$company) {
            throw $this->createAccessDeniedException('Aucune entreprise associée à cet utilisateur.');
        }
        $invoice->setReference($this->referenceGenerator->nextInvoiceReference($company));

        $form = $this->createForm(SalesDocumentForm::class, $invoice);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $em->persist($invoice);
            $em->flush();

            return $this->redirectToRoute('app_sales_document_show', [
                'id' => $invoice->getId(),
                'created' => 1,
            ], Response::HTTP_SEE_OTHER);

        }

        return $this->render('sales_document/new.html.twig', [
            'form' => $form,
            'salesDocument' => $invoice,
        ]);
    }

    #[Route('/sales-document/from-estimate/{salesDocument}', name: 'app_sales_document_from_estimate')]
    public function createFromEstimate(
        SalesDocument $salesDocument,
        EntityManagerInterface $em,
        SalesDocumentInvoiceProgress $invoiceProgress
    ): Response {
        $this->assertSalesDocumentCompany($salesDocument);

        // Vérifier que le document est bien un devis
        if (!$salesDocument->isEstimate()) {
            throw $this->createNotFoundException('Ce document n’est pas un devis valide.');
        }
        // Nouveau SalesDocument
        $estimateRelated = $em->getRepository(Estimate::class)->find($salesDocument->getEstimate()?->getId());
       // dd($salesDocument);
        $invoice = $this->createInvoiceBase();
        $invoice->setInvoiceDate($salesDocument->getInvoiceDate());
        $company = $this->getUser()?->getCompany();
        if (!$company) {
            throw $this->createAccessDeniedException('Aucune entreprise associée à cet utilisateur.');
        }
        $invoice->setReference($this->referenceGenerator->nextInvoiceReference($company));
        $invoice->setClient($salesDocument->getResolvedClient());
        $invoice->setEstimate($estimateRelated);
        $invoice->setStatus('draft');
        if ($estimateRelated) {
            $this->applyVatFromRate($invoice, $estimateRelated->getVatRate());
        }

        foreach ($invoiceProgress->createInvoiceItems($salesDocument) as $newItem) {
            $invoice->addSalesDocumentItem($newItem);
        }

        $em->persist($invoice);
        $em->flush();

        return $this->redirectToRoute('app_sales_document_show', ['id' => $invoice->getId()]);
    }

    private function createInvoiceBase(): SalesDocument
    {
        $invoice = new SalesDocument();
        $invoice->setType(SalesDocument::TYPE_INVOICE);
        $invoice->setCreatedAt(new \DateTimeImmutable());
        $company = $this->getUser()?->getCompany();
        if ($company) {
            $invoice->setCompany($company);
        }

        return $invoice;
    }

    private function applyVatFromRate(SalesDocument $salesDocument, ?float $rate): void
    {
        $rate = (float) ($rate ?? 0.0);
        $salesDocument->setVatRate($rate);
        $salesDocument->setTaxApplied($rate > 0);
    }

    private function getWordTemplatePath(SalesDocument $salesDocument): ?string
    {
        $company = $salesDocument->getCompany();
        if (!$company) {
            return null;
        }

        $type = $salesDocument->isEstimate() ? DocumentTemplate::TYPE_ESTIMATE : DocumentTemplate::TYPE_INVOICE;
        $repo = $this->entityManager->getRepository(DocumentTemplate::class);

        $template = $repo->findOneBy([
            'company' => $company,
            'type' => $type,
            'format' => DocumentTemplate::FORMAT_WORD,
            'isDefault' => true,
        ]);

        if (!$template) {
            $template = $repo->findOneBy(
                [
                    'company' => $company,
                    'type' => $type,
                    'format' => DocumentTemplate::FORMAT_WORD,
                ],
                ['createdAt' => 'DESC']
            );
        }

        if (!$template) {
            return null;
        }

        $relativePath = $template->getFilePath();
        $fullPath = rtrim((string) $this->getParameter('kernel.project_dir'), '/') . '/public/' . ltrim($relativePath, '/');

        return file_exists($fullPath) ? $fullPath : null;
    }

    private function buildTemplateData(SalesDocument $salesDocument): array
    {
        $company = $salesDocument->getCompany();
        $client = $salesDocument->getResolvedClient();

        $currency = $salesDocument->getResolvedCurrency('EUR');
        $formatMoney = fn (?string $amount) => $this->toolsHelper->formatCurrency($amount ?? 0, $currency);
        $clean = fn (?string $value) => $this->toWordText((string) ($value ?? ''));

        $items = [];
        foreach ($salesDocument->getSalesDocumentItems() as $item) {
            $qty = $item->getQuantity() ?? 0;
            $unit = $item->getUnitPrice() ?? 0;
            $total = (float) $qty * (float) $unit;
            $items[] = [
                'description' => $clean($item->getDescription() ?? ''),
                'quantity' => $clean((string) $qty),
                'unit_price' => $clean($formatMoney((string) $unit)),
                'total' => $clean($formatMoney((string) $total)),
            ];
        }

        return [
            'scalar' => [
                'company_name' => $clean($company?->getName() ?? ''),
                'company_ice' => $clean($company?->getIce() ?? ''),
                'company_if' => $clean($company?->getFiscalId() ?? ''),
                'company_tp' => $clean($company?->getTaxProfessional() ?? ''),
                'company_rc' => $clean($company?->getRcNumber() ?? ''),
                'company_address' => $clean($company?->getAddress() ?? ''),
                'company_city' => $clean($company?->getCity() ?? ''),
                'company_country' => $clean($company?->getCountry() ?? ''),
                'company_phone' => $clean($company?->getPhone() ?? ''),
                'company_email' => $clean($company?->getEmail() ?? ''),
                'company_logo' => $company?->getLogoPath() ?? '',
                'reference' => $clean($salesDocument->getReference() ?? ''),
                'type' => $clean($salesDocument->getType() ?? ''),
                'date' => $clean(($salesDocument->getInvoiceDate() ?? $salesDocument->getCreatedAt())?->format('d/m/Y') ?? ''),
                'client_name' => $clean($client?->getName() ?? ''),
                'client_email' => $clean($client?->getEmail() ?? ''),
                'client_phone' => $clean($client?->getPhone() ?? ''),
                'client_address' => $clean($client?->getAddress() ?? ''),
                'client_country' => $clean($client?->getCountry() ?? ''),
                'total_ht' => $clean($formatMoney((string) $salesDocument->getTotalHT())),
                'total_ttc' => $clean($formatMoney((string) $salesDocument->getTotalTTC())),
                'vat_rate' => $clean((string) $salesDocument->getVatRate()),
                'notes' => $clean($salesDocument->getNotes() ?? ''),
            ],
            'items' => $items,
        ];
    }

    private function toWordText(string $value): string
    {
        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = str_replace(['&nbsp;', '&#160;'], ' ', $value);
        $value = str_replace("\xc2\xa0", ' ', $value); // nbsp
        $value = strip_tags($value);
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
        $value = trim($value);
        return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private function sanitizeFilename(string $name): string
    {
        $name = str_replace(['/', '\\'], '-', $name);
        $name = preg_replace('/[^A-Za-z0-9._-]/', '-', $name) ?? $name;
        $name = trim($name, '-');
        return $name !== '' ? $name : 'document';
    }

    private function assertSalesDocumentCompany(SalesDocument $salesDocument): void
    {
        $company = $this->getUser()?->getCompany();
        if (!$company || $salesDocument->getCompany()?->getId() !== $company->getId()) {
            throw $this->createAccessDeniedException('Accès refusé.');
        }
    }
}
