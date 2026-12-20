<?php
namespace App\Controller;

use App\Repository\ClientRepository;
use App\Repository\EstimateRepository;
use App\Repository\ExpenseRepository;
use App\Repository\PaymentRepository;
use App\Repository\ProjectRepository;
use App\Repository\SalesDocumentRepository;
use App\Repository\SupplierInvoiceRepository;
use App\Service\BillingCollectionComparison;
use App\Service\DashboardNotificationProvider;
use App\Service\MadCurrencyConverter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\UX\Chartjs\Builder\ChartBuilderInterface;
use Symfony\UX\Chartjs\Model\Chart;
use Symfony\Contracts\Translation\TranslatorInterface;
use \NumberFormatter;
use App\Service\CompanySettings;

class HomeController extends AbstractController
{
    #[Route('/', name: 'home')]
    public function index(
        ClientRepository $clientRepository,
        ProjectRepository $projectRepository,
        EstimateRepository $estimateRepository,
        PaymentRepository $paymentRepository,
        SalesDocumentRepository $salesDocumentRepository,
        ChartBuilderInterface $chartBuilder,
        CompanySettings $settings,
        BillingCollectionComparison $billingCollectionComparison,
        DashboardNotificationProvider $dashboardNotificationProvider,
        TranslatorInterface $translator
    ): Response {
        $company = $this->getUser()?->getCompany();
        if (!$company) {
            throw $this->createAccessDeniedException('Aucune entreprise associée à cet utilisateur.');
        }

        $activityStartDate = $settings->getDate($company, CompanySettings::KEY_ACTIVITY_START_DATE, new \DateTimeImmutable('2017-01-01'));
        $activityEndDate = new \DateTimeImmutable('now');

        $totalClients = (int) $clientRepository->createQueryBuilder('c')
            ->select('COUNT(c.id)')
            ->andWhere('c.company = :company')
            ->andWhere('COALESCE(c.firstContactAt, c.createdAt) >= :start')
            ->setParameter('company', $company)
            ->setParameter('start', $activityStartDate)
            ->getQuery()
            ->getSingleScalarResult();

        $totalProjects = (int) $projectRepository->createQueryBuilder('p')
            ->select('COUNT(p.id)')
            ->andWhere('p.company = :company')
            ->andWhere('COALESCE(p.startDate, p.createdAt) >= :start')
            ->setParameter('company', $company)
            ->setParameter('start', $activityStartDate)
            ->getQuery()
            ->getSingleScalarResult();

        $totalEstimates = (int) $estimateRepository->createQueryBuilder('e')
            ->select('COUNT(e.id)')
            ->andWhere('e.company = :company')
            ->andWhere('COALESCE(e.startDate, e.createdAt) >= :start')
            ->setParameter('company', $company)
            ->setParameter('start', $activityStartDate)
            ->getQuery()
            ->getSingleScalarResult();

        $totalInvoices = (int) $salesDocumentRepository->createQueryBuilder('s')
            ->select('COUNT(s.id)')
            ->andWhere('s.company = :company')
            ->andWhere('s.type = :type')
            ->andWhere('COALESCE(s.invoiceDate, s.createdAt) >= :start')
            ->setParameter('company', $company)
            ->setParameter('type', 'invoice')
            ->setParameter('start', $activityStartDate)
            ->getQuery()
            ->getSingleScalarResult();

        $totalSalesEstimates = (int) $salesDocumentRepository->createQueryBuilder('s')
            ->select('COUNT(s.id)')
            ->andWhere('s.company = :company')
            ->andWhere('s.type = :type')
            ->andWhere('COALESCE(s.invoiceDate, s.createdAt) >= :start')
            ->setParameter('company', $company)
            ->setParameter('type', 'estimate')
            ->setParameter('start', $activityStartDate)
            ->getQuery()
            ->getSingleScalarResult();

        $overdueDays = $settings->getInt($company, CompanySettings::KEY_OVERDUE_DAYS, 45);
        $overdueBefore = (new \DateTimeImmutable('now'))->modify(sprintf('-%d days', $overdueDays));
        $overdueInvoices = $salesDocumentRepository->findOverdueInvoices($company, $overdueBefore);
        $dashboardNotifications = $dashboardNotificationProvider->getNotifications($company, $overdueDays);

        $data = $clientRepository->countClientsGroupedByYear(
            $company,
            \DateTime::createFromImmutable($activityStartDate),
            \DateTime::createFromImmutable($activityEndDate)
        );

        $clientData = $chartBuilder->createChart(Chart::TYPE_BAR);
        $clientData->setData([
            'labels' => array_keys($data),
            'datasets' => [[
                'label' => 'Nouveaux clients par année',
                'backgroundColor' => 'rgba(54, 162, 235, 0.5)',
                'borderColor' => 'rgb(54, 162, 235)',
                'data' => array_values($data),
            ]],
        ]);

        $clientData->setOptions([
            'responsive' => true,
            'maintainAspectRatio' => false,
            'scales' => [
                'y' => [
                    'beginAtZero' => true,
                    'ticks' => [
                        'stepSize' => 1,    // incréments de 1 (valeurs entières)
                        'precision' => 0,   // pas de décimales
                    ],
                ],
            ],
        ]);


        $projectData = $projectRepository->countProjectsActiveByYear(
            $company,
            \DateTime::createFromImmutable($activityStartDate),
            \DateTime::createFromImmutable($activityEndDate)
        );
        $projectChart = $chartBuilder->createChart(Chart::TYPE_BAR);
        $projectChart->setData([
            'labels' => array_keys($projectData),
            'datasets' => [[
                'label' => 'Projets par année (par startDate)',
                'backgroundColor' => 'rgba(75, 192, 192, 0.5)',
                'borderColor' => 'rgb(75, 192, 192)',
                'data' => array_values($projectData),
            ]],
        ]);
        $projectChart->setOptions([
            'scales' => [
                'y' => [
                    'beginAtZero' => true,
                    'ticks' => [
                        'stepSize' => 1,    // incréments de 1 (valeurs entières)
                        'precision' => 0,   // pas de décimales
                    ],
                ],
            ],
        ]);





        // Graph réellement paies
        $payments = $paymentRepository->findPaymentsForReports($company);
        $revenuesFromPayments = [];

        foreach ($payments as $payment) {
            $paymentDate = $payment->getDate();
            if ($paymentDate < $activityStartDate) {
                continue;
            }

            $salesDocument = $payment->getSalesDocument();
            $project       = $payment->getSalesDocument()->getProject();

            // On tente de récupérer le client depuis la facture, sinon depuis le projet
            $client = $salesDocument?->getClient() ?? $project?->getClient();
            if (!$client) continue; // on skip si aucun client n'existe

            $devise = $client?->getCurrency() ?? $project?->getCurrency() ?? 'EUR'; // fallback devise si besoin
            $key = $client->getName() . ' (' . $devise . ')';

            $revenuesFromPayments[$key] = ($revenuesFromPayments[$key] ?? 0) + $payment->getAmount();
        }


        // Préparer les labels et données pour le chart
        $clientsPayments = array_keys($revenuesFromPayments);
        $revenuesPayments = array_values($revenuesFromPayments);

        $paymentsChart = $chartBuilder->createChart(Chart::TYPE_PIE);
        $paymentsChart->setData([
            'labels' => $clientsPayments,
            'datasets' => [[
                'label' => 'Revenus réels par paiements',
                'backgroundColor' => ['#4ade80', '#60a5fa', '#facc15', '#f87171', '#f472b6', '#a78bfa'],
                'data' => $revenuesPayments,
            ]],
        ]);
        $paymentsChart->setOptions([
            'responsive' => true,
            'maintainAspectRatio' => false,
            'plugins' => [
                'legend' => [
                    'position' => 'bottom',
                    'align' => 'start',
                    'labels' => [
                        'color' => '#6b7280',
                        'font' => [
                            'size' => 11,
                        ],
                        'boxWidth' => 12,
                        'boxHeight' => 12,
                        'padding' => 10,
                        'usePointStyle' => true,
                        'pointStyle' => 'circle',
                    ],
                ],
            ],
        ]);


        // EstimateStats Graph
        $estimateStats = [];
        $estimateCounts = $salesDocumentRepository->countEstimatesByStatus($company, $activityStartDate);
        foreach ($estimateCounts as $row) {
            $status = (string) $row['status'];
            $total = (int) $row['total'];
            switch ($status) {
                case 'draft':    $label = 'Brouillon'; break;
                case 'sent':     $label = 'Envoyé'; break;
                case 'accepted': $label = 'Accepté'; break;
                case 'rejected': $label = 'Refusé'; break;
                case 'expired':  $label = 'Expiré'; break;
                default:         $label = $status; break;
            }
            $estimateStats[$label] = ($estimateStats[$label] ?? 0) + $total;
        }
        $estimateChart = $chartBuilder->createChart(Chart::TYPE_DOUGHNUT);
        $estimateChart->setData([
            'labels' => array_keys($estimateStats),
            'datasets' => [[
                'label' => 'Devis',
                'backgroundColor' => ['#facc15','#60a5fa','#4ade80','#f87171'],
                'data' => array_values($estimateStats),
            ]],
        ]);
        $estimateChart->setOptions([
            'responsive' => true,
            'maintainAspectRatio' => false,
            'plugins' => [
                'legend' => [
                    'position' => 'bottom',
                    'labels' => [
                        'color' => '#6b7280',
                        'font' => [
                            'size' => 11,
                        ],
                    ],
                ],
            ],
        ]);


        $invoicesByYear = [];
        $externalInvoicesByYear = [];
        $totalExternalInvoices = 0;
        $invoiceCounts = $salesDocumentRepository->countInvoicesByYearAndExternal($company, $activityStartDate);
        foreach ($invoiceCounts as $row) {
            $year = (string) $row['year'];
            $total = (int) $row['total'];
            $isExternal = (bool) $row['external_flag'];

            $invoicesByYear[$year] = ($invoicesByYear[$year] ?? 0) + $total;
            if ($isExternal) {
                $externalInvoicesByYear[$year] = ($externalInvoicesByYear[$year] ?? 0) + $total;
                $totalExternalInvoices += $total;
            }
        }

        // Crée le chart
        ksort($invoicesByYear); // Trie par année croissante

        $labels = array_keys($invoicesByYear);
        $externalData = [];
        foreach ($labels as $label) {
            $externalData[] = $externalInvoicesByYear[$label] ?? 0;
        }

        $invoiceChart = $chartBuilder->createChart(Chart::TYPE_BAR);
        $invoiceChart->setData([
            'labels' => $labels,
            'datasets' => [[
                'label' => 'Nombre de factures par année',
                'backgroundColor' => 'rgba(255, 159, 64, 0.5)',
                'borderColor' => 'rgb(255, 159, 64)',
                'data' => array_values($invoicesByYear),
            ], [
                'label' => 'Factures externes',
                'backgroundColor' => 'rgba(234, 88, 12, 0.5)',
                'borderColor' => 'rgb(234, 88, 12)',
                'data' => $externalData,
            ]],
        ]);
        $invoiceChart->setOptions([
            'responsive' => true,
            'maintainAspectRatio' => false,
            'scales' => [
                'y' => ['beginAtZero' => true, 'ticks' => ['precision' => 0]],
            ],
        ]);

        $comparisonStartDate = (new \DateTimeImmutable('first day of this month midnight'))->modify('-11 months');
        $comparisonEndDate = $comparisonStartDate->modify('+12 months');
        $billingComparison = $billingCollectionComparison->compare(
            $salesDocumentRepository->findInvoicesForBillingComparison(
                $company,
                $comparisonStartDate,
                $comparisonEndDate
            ),
            $paymentRepository->findPaymentsForBillingComparison(
                $company,
                $comparisonStartDate,
                $comparisonEndDate
            ),
            $comparisonStartDate,
            12
        );

        $financialSummary = [];
        $currencies = array_unique(array_merge(
            array_keys($billingComparison['billed']),
            array_keys($billingComparison['collected'])
        ));
        sort($currencies);

        foreach ($currencies as $currency) {
            $billed = array_sum($billingComparison['billed'][$currency] ?? []);
            $collected = array_sum($billingComparison['collected'][$currency] ?? []);
            $financialSummary[$currency] = [
                'billed' => $billed,
                'collected' => $collected,
                'outstanding' => max(0.0, $billed - $collected),
            ];
        }

        $billingCollectionDatasets = [];
        $currencyColors = [
            ['rgba(37, 99, 235, 0.65)', 'rgb(37, 99, 235)', 'rgba(34, 197, 94, 0.65)', 'rgb(34, 197, 94)'],
            ['rgba(124, 58, 237, 0.65)', 'rgb(124, 58, 237)', 'rgba(249, 115, 22, 0.65)', 'rgb(249, 115, 22)'],
            ['rgba(8, 145, 178, 0.65)', 'rgb(8, 145, 178)', 'rgba(219, 39, 119, 0.65)', 'rgb(219, 39, 119)'],
        ];

        foreach (array_keys($billingComparison['billed']) as $index => $currency) {
            $colors = $currencyColors[$index % count($currencyColors)];
            $billingCollectionDatasets[] = [
                'label' => $translator->trans('home.billing_collection_billed', ['%currency%' => $currency]),
                'backgroundColor' => $colors[0],
                'borderColor' => $colors[1],
                'borderWidth' => 1,
                'data' => $billingComparison['billed'][$currency],
            ];
            $billingCollectionDatasets[] = [
                'label' => $translator->trans('home.billing_collection_collected', ['%currency%' => $currency]),
                'backgroundColor' => $colors[2],
                'borderColor' => $colors[3],
                'borderWidth' => 1,
                'data' => $billingComparison['collected'][$currency],
            ];
        }

        $billingCollectionChart = $chartBuilder->createChart(Chart::TYPE_BAR);
        $billingCollectionChart->setData([
            'labels' => $billingComparison['labels'],
            'datasets' => $billingCollectionDatasets,
        ]);
        $billingCollectionChart->setOptions([
            'responsive' => true,
            'maintainAspectRatio' => false,
            'interaction' => [
                'mode' => 'index',
                'intersect' => false,
            ],
            'scales' => [
                'y' => [
                    'beginAtZero' => true,
                ],
            ],
            'plugins' => [
                'legend' => [
                    'position' => 'bottom',
                ],
            ],
        ]);

        return $this->render('home/index.html.twig', [
         //   'revenuesGlobalChart' => $revenuesGlobalChart,
            'clientDataChart' => $clientData,
            'projectDataChart' => $projectChart,
            'paymentsChart' => $paymentsChart,
            'hasPaymentsStats' => count($revenuesFromPayments) > 0,
            'totalClients' => $totalClients,
            'totalProjects' => $totalProjects,
            'totalEstimates' => $totalEstimates,
            'totalSalesEstimates' => $totalSalesEstimates,
            'totalInvoices' => $totalInvoices,
            'totalExternalInvoices' => $totalExternalInvoices,
            'legalForm' => $company->getLegalForm(),
            'estimateChart' => $estimateChart,
            'invoiceChart' => $invoiceChart,
            'billingCollectionChart' => $billingCollectionChart,
            'hasBillingCollectionData' => $billingCollectionDatasets !== [],
            'financialSummary' => $financialSummary,
            'dashboardNotifications' => $dashboardNotifications,
            'overdueInvoices' => $overdueInvoices,
            'overdueDays' => $overdueDays,
        ]);
    }


    #[Route('/stats/ca/trimestre', name: 'stats_ca_trimestre')]
    public function caParTrimestre(
        PaymentRepository $paymentRepository,
        \App\Repository\PrestationRepository $prestationRepository,
        ChartBuilderInterface $chartBuilder,
        Request $request,
        CompanySettings $settings
    ): Response {
        $company = $this->getUser()?->getCompany();
        if (!$company) {
            throw $this->createAccessDeniedException('Aucune entreprise associée à cet utilisateur.');
        }

        if ($company->getLegalForm() === 'SARL_AU') {
            $anneeSelectionnee = $request->query->get('annee', date('Y'));
            return $this->redirectToRoute('stats_ca_annuel', ['annee' => $anneeSelectionnee]);
        }

        $anneeSelectionnee = $request->query->get('annee', date('Y')); // année par défaut
        $startDate = $settings->getDate($company, CompanySettings::KEY_ACTIVITY_START_DATE, new \DateTimeImmutable('2017-01-01'));
        $anneeDebut = (int) $startDate->format('Y');
        $anneesDisponibles = range($anneeDebut, date('Y'));

        $payments = $paymentRepository->findPaymentsForReports($company); // ✅ paiement réel
        $revenusParTrimestreEtClient = [];
        $totauxParTrimestreParDevise = [];

        $trimestrePeriodes = [
            'T1' => 'Janv - Mars',
            'T2' => 'Avril - Juin',
            'T3' => 'Juil - Sept',
            'T4' => 'Oct - Déc',
        ];

        foreach ($payments as $payment) {
            $salesDocument = $payment->getSalesDocument();
            $project = $salesDocument?->getProject();

            // Récupère le client via facture ou projet
            $client = $salesDocument?->getClient() ?? $project?->getClient();
            if (!$client) continue;

            $devise = $client->getCurrency() ?? $project?->getCurrency() ?? 'EUR';
            $key = $client->getName() . ' (' . $devise . ')';

            $paymentDate = $payment->getDate();
            if (!$paymentDate) continue;

            if ($paymentDate < $startDate) continue;

            $year = $paymentDate->format('Y');
            if ($year != $anneeSelectionnee) continue;

            $quarterNumber = (int) ceil($paymentDate->format('m') / 3);
            $quarter = 'T' . $quarterNumber;
            $periode = sprintf('%s-%s (%s)', $year, $quarter, $trimestrePeriodes[$quarter]);

            if (!isset($revenusParTrimestreEtClient[$periode])) {
                $revenusParTrimestreEtClient[$periode] = [];
            }
            if (!isset($revenusParTrimestreEtClient[$periode][$key])) {
                $revenusParTrimestreEtClient[$periode][$key] = 0;
            }

            $amount = $payment->getAmount();
            $revenusParTrimestreEtClient[$periode][$key] += $amount;

            if (!isset($totauxParTrimestreParDevise[$periode])) {
                $totauxParTrimestreParDevise[$periode] = [];
            }
            $totauxParTrimestreParDevise[$periode][$devise] =
                ($totauxParTrimestreParDevise[$periode][$devise] ?? 0) + $amount;
        }

        // Crée les charts
        $charts = [];
        foreach ($revenusParTrimestreEtClient as $periode => $clients) {
            $chart = $chartBuilder->createChart(Chart::TYPE_PIE);

            $chart->setData([
                'labels' => array_keys($clients),
                'datasets' => [[
                    'label' => 'CA ' . $periode,
                    'backgroundColor' => ['#4ade80', '#60a5fa', '#facc15', '#f87171'],
                    'data' => array_values($clients),
                ]],
            ]);
            $chart->setOptions([
                'plugins' => [
                    'legend' => [
                        'position' => 'right',
                        'labels' => [
                            'color' => '#e5e7eb',
                            'font' => [
                                'size' => 12,
                            ],
                            'boxWidth' => 14,
                            'boxHeight' => 14,
                            'padding' => 12,
                        ],
                    ],
                ],
            ]);
            $charts[$periode] = $chart;
        }


        // CA N Current

        $totauxParDevise = [];
        $totauxParDeviseExternesAnnee = [];

        foreach ($payments as $payment) {
            $paymentDate = $payment->getDate();
            if (!$paymentDate) continue;

            if ($paymentDate < $startDate) continue;

            $year = $paymentDate->format('Y');
            if ($year != $anneeSelectionnee) continue;

            if ($paymentDate < $startDate) continue;

            $salesDocument = $payment->getSalesDocument();
            $project = $salesDocument?->getProject();

            $client = $salesDocument?->getClient() ?? $project?->getClient();
            if (!$client) continue;

            $devise = $client->getCurrency() ?? $project?->getCurrency() ?? 'EUR';

            $totauxParDevise[$devise] = ($totauxParDevise[$devise] ?? 0)
                + $this->getReportAmount($payment, $company->getLegalForm() === 'SARL_AU');

            if ($salesDocument && $salesDocument->isExternalInvoice()) {
                $totauxParDeviseExternesAnnee[$devise] =
                    ($totauxParDeviseExternesAnnee[$devise] ?? 0)
                    + $this->getReportAmount($payment, $company->getLegalForm() === 'SARL_AU');
            }
        }

        // formatage propre "fr"
        $fmt = new NumberFormatter('fr_FR', NumberFormatter::DECIMAL);
        $fmt->setAttribute(NumberFormatter::FRACTION_DIGITS, 2);

        $taxImpotRate = $settings->getFloat($company, CompanySettings::KEY_TAX_IMPOT_RATE, 0.01);
        $taxImpotRatePercent = $taxImpotRate * 100;
        $taxImpotRateLabel = rtrim(rtrim($fmt->format($taxImpotRatePercent), '0'), ',');

        // CA depuis le début (toutes années)
        $totauxParDeviseGlobal = [];
        $totauxParDeviseGlobalExternes = [];
        $totauxParAnneeParDevise = [];
        $totauxExternesParAnneeParDevise = [];
        foreach ($payments as $payment) {
            $paymentDate = $payment->getDate();
            if (!$paymentDate) continue;

            if ($paymentDate < $startDate) continue;

            $salesDocument = $payment->getSalesDocument();
            $project = $salesDocument?->getProject();

            $client = $salesDocument?->getClient() ?? $project?->getClient();
            if (!$client) continue;

            $devise = $client->getCurrency() ?? $project?->getCurrency() ?? 'EUR';
            $year = (int) $paymentDate->format('Y');

            $totauxParDeviseGlobal[$devise] =
                ($totauxParDeviseGlobal[$devise] ?? 0)
                + $this->getReportAmount($payment, $company->getLegalForm() === 'SARL_AU');
            $totauxParAnneeParDevise[$devise][$year] =
                ($totauxParAnneeParDevise[$devise][$year] ?? 0) + $payment->getAmount();

            if ($salesDocument && $salesDocument->isExternalInvoice()) {
                $totauxParDeviseGlobalExternes[$devise] =
                ($totauxParDeviseGlobalExternes[$devise] ?? 0)
                + $this->getReportAmount($payment, $company->getLegalForm() === 'SARL_AU');
                $totauxExternesParAnneeParDevise[$devise][$year] =
                    ($totauxExternesParAnneeParDevise[$devise][$year] ?? 0) + $payment->getAmount();
            }
        }

        $caGlobalAffichage = [];
        foreach ($totauxParDeviseGlobal as $devise => $montant) {
            $caGlobalAffichage[] = $fmt->format($montant) . ' ' . $devise;
        }

        $caGlobalTexte = $caGlobalAffichage ? implode(' • ', $caGlobalAffichage) : '0';

        $bestYearsAffichage = [];
        $bestYears = [];
        $annualRevenueDetails = [];
        foreach ($totauxParAnneeParDevise as $devise => $totauxParAnnee) {
            if ($totauxParAnnee === []) {
                continue;
            }

            arsort($totauxParAnnee);
            $bestYear = (int) array_key_first($totauxParAnnee);
            $bestAmount = (float) $totauxParAnnee[$bestYear];
            $bestYears[$devise] = [
                'year' => $bestYear,
                'amount' => $bestAmount,
            ];
            $bestYearsAffichage[] = sprintf('%s : %d (%s %s)', $devise, $bestYear, $fmt->format($bestAmount), $devise);

            krsort($totauxParAnnee);
            foreach ($totauxParAnnee as $year => $amount) {
                $annualRevenueDetails[] = sprintf('%d · %s : %s %s', (int) $year, $devise, $fmt->format((float) $amount), $devise);
            }
        }

        $bestYearTexte = $bestYearsAffichage ? implode(' • ', $bestYearsAffichage) : '0';

        $caGlobalExternesAffichage = [];
        foreach ($totauxParDeviseGlobalExternes as $devise => $montant) {
            $caGlobalExternesAffichage[] = $fmt->format($montant) . ' ' . $devise;
        }
        $caGlobalExternesTexte =
            $caGlobalExternesAffichage ? implode(' • ', $caGlobalExternesAffichage) : '0';

        $gainGlobalTexte = null;
        $bestYearEstimatedGainTexte = null;
        if ($company->getLegalForm() === 'AE') {
            $prestationsGlobal = $prestationRepository->createQueryBuilder('p')
                ->innerJoin('p.salesDocument', 'sd')
                ->andWhere('p.company = :company')
                ->andWhere('sd.company = :company')
                ->andWhere('COALESCE(sd.invoiceDate, sd.createdAt) >= :start')
                ->setParameter('company', $company)
                ->setParameter('start', $startDate)
                ->getQuery()
                ->getResult();

            $prestationsGlobalParDevise = [];
            $prestationsParAnneeParDevise = [];
            foreach ($prestationsGlobal as $prestation) {
                $salesDocument = $prestation->getSalesDocument();
                if (!$salesDocument) {
                    continue;
                }
                $devise = $salesDocument->getResolvedCurrency();
                $prestationsGlobalParDevise[$devise] =
                    ($prestationsGlobalParDevise[$devise] ?? 0) + $prestation->getTotal();

                $invoiceDate = $salesDocument->getInvoiceDate() ?? $salesDocument->getCreatedAt();
                if ($invoiceDate === null) {
                    continue;
                }
                $year = (int) $invoiceDate->format('Y');
                $prestationsParAnneeParDevise[$devise][$year] =
                    ($prestationsParAnneeParDevise[$devise][$year] ?? 0) + $prestation->getTotal();
            }

            $allDevisesGlobal = array_unique(array_merge(
                array_keys($totauxParDeviseGlobal),
                array_keys($totauxParDeviseGlobalExternes),
                array_keys($prestationsGlobalParDevise)
            ));

            $gainGlobalAffichage = [];
            foreach ($allDevisesGlobal as $devise) {
                $gain = ($totauxParDeviseGlobal[$devise] ?? 0)
                    - ($totauxParDeviseGlobalExternes[$devise] ?? 0)
                    - ($prestationsGlobalParDevise[$devise] ?? 0);
                $gainGlobalAffichage[] = $fmt->format($gain) . ' ' . $devise;
            }

            $gainGlobalTexte = $gainGlobalAffichage ? implode(' • ', $gainGlobalAffichage) : '0';

            $bestYearEstimatedGainAffichage = [];
            foreach ($bestYears as $devise => $bestYearData) {
                $year = $bestYearData['year'];
                $gain = $bestYearData['amount']
                    - ($totauxExternesParAnneeParDevise[$devise][$year] ?? 0)
                    - ($prestationsParAnneeParDevise[$devise][$year] ?? 0);
                $bestYearEstimatedGainAffichage[] = sprintf('%s : %d (%s %s)', $devise, $year, $fmt->format($gain), $devise);
            }

            $bestYearEstimatedGainTexte = $bestYearEstimatedGainAffichage ? implode(' • ', $bestYearEstimatedGainAffichage) : '0';
        }

        // Ratios par trimestre (impôts)
        $ratiosParTrimestre = [];
        foreach ($totauxParTrimestreParDevise as $periode => $parDevise) {
            $impotsAffichage = [];

            foreach ($parDevise as $devise => $montant) {
                $impotsAffichage[] = $fmt->format($montant * $taxImpotRate) . ' ' . $devise;
            }

            $ratiosParTrimestre[$periode] = [
                'impots' => $impotsAffichage ? implode(' • ', $impotsAffichage) : '0',
            ];
        }

        $caAnneeAffichage = [];
        foreach ($totauxParDevise as $devise => $montant) {
            $caAnneeAffichage[] = $fmt->format($montant) . ' ' . $devise;
        }

        $caAnneeTexte = $caAnneeAffichage ? implode(' • ', $caAnneeAffichage) : '0';
        // CA N Current


        // CA N-1
        $anneePrecedente = (int) $anneeSelectionnee - 1;
        $totauxParDeviseN1 = [];

        foreach ($payments as $payment) {
            $paymentDate = $payment->getDate();
            if (!$paymentDate) continue;

            if ($paymentDate < $startDate) continue;

            $year = $paymentDate->format('Y');
            if ($year != $anneePrecedente) continue;

            $salesDocument = $payment->getSalesDocument();
            $project = $salesDocument?->getProject();

            $client = $salesDocument?->getClient() ?? $project?->getClient();
            if (!$client) continue;

            $devise = $client->getCurrency() ?? $project?->getCurrency() ?? 'EUR';

            $totauxParDeviseN1[$devise] =
                ($totauxParDeviseN1[$devise] ?? 0)
                + $this->getReportAmount($payment, $company->getLegalForm() === 'SARL_AU');
        }
        $caAnneePrecedenteAffichage = [];
        foreach ($totauxParDeviseN1 as $devise => $montant) {
            $caAnneePrecedenteAffichage[] = $fmt->format($montant) . ' ' . $devise;
        }

        $caAnneePrecedenteTexte =
            $caAnneePrecedenteAffichage ? implode(' • ', $caAnneePrecedenteAffichage) : '0';
        // CA N-1


        $gainAnneeTexte = null;
        $gainDetails = null;
        if ($company->getLegalForm() === 'AE') {
            $yearStart = new \DateTimeImmutable($anneeSelectionnee . '-01-01 00:00:00');
            $yearEnd = new \DateTimeImmutable($anneeSelectionnee . '-12-31 23:59:59');
            $effectiveStart = $startDate > $yearStart ? $startDate : $yearStart;

            $prestations = $prestationRepository->createQueryBuilder('p')
                ->innerJoin('p.salesDocument', 'sd')
                ->andWhere('p.company = :company')
                ->andWhere('sd.company = :company')
                ->andWhere('COALESCE(sd.invoiceDate, sd.createdAt) >= :start')
                ->andWhere('COALESCE(sd.invoiceDate, sd.createdAt) <= :end')
                ->setParameter('company', $company)
                ->setParameter('start', $effectiveStart)
                ->setParameter('end', $yearEnd)
                ->getQuery()
                ->getResult();

            $prestationsParDevise = [];
            foreach ($prestations as $prestation) {
                $salesDocument = $prestation->getSalesDocument();
                if (!$salesDocument) {
                    continue;
                }
                $devise = $salesDocument->getResolvedCurrency();
                $prestationsParDevise[$devise] =
                    ($prestationsParDevise[$devise] ?? 0) + $prestation->getTotal();
            }

            $allDevises = array_unique(array_merge(
                array_keys($totauxParDevise),
                array_keys($totauxParDeviseExternesAnnee),
                array_keys($prestationsParDevise)
            ));

            $gainAffichage = [];
            foreach ($allDevises as $devise) {
                $gain = ($totauxParDevise[$devise] ?? 0)
                    - ($totauxParDeviseExternesAnnee[$devise] ?? 0)
                    - ($prestationsParDevise[$devise] ?? 0);
                $gainAffichage[] = $fmt->format($gain) . ' ' . $devise;
            }

            $gainAnneeTexte = $gainAffichage ? implode(' • ', $gainAffichage) : '0';

            $externesAffichage = [];
            foreach ($totauxParDeviseExternesAnnee as $devise => $montant) {
                $externesAffichage[] = $fmt->format($montant) . ' ' . $devise;
            }
            $externesTexte = $externesAffichage ? implode(' • ', $externesAffichage) : '0';

            $prestationsAffichage = [];
            foreach ($prestationsParDevise as $devise => $montant) {
                $prestationsAffichage[] = $fmt->format($montant) . ' ' . $devise;
            }
            $prestationsTexte = $prestationsAffichage ? implode(' • ', $prestationsAffichage) : '0';

            $gainDetails = [
                'externes' => $externesTexte,
                'prestations' => $prestationsTexte,
            ];
        }

        return $this->render('stats/trimestriels.html.twig', [
            'charts' => $charts,
            'ratiosParTrimestre' => $ratiosParTrimestre,
            'taxImpotRateLabel' => $taxImpotRateLabel,
            'annees' => $anneesDisponibles,
            'anneeSelectionnee' => $anneeSelectionnee,
            'caAnneeTexte' => $caAnneeTexte,
            'caGlobalTexte' => $caGlobalTexte,
            'bestYearTexte' => $bestYearTexte,
            'bestYearEstimatedGainTexte' => $bestYearEstimatedGainTexte,
            'annualRevenueDetails' => $annualRevenueDetails,
            'caGlobalExternesTexte' => $caGlobalExternesTexte,
            'gainGlobalTexte' => $gainGlobalTexte,
            'caAnneePrecedenteTexte' => $caAnneePrecedenteTexte,
            'gainAnneeTexte' => $gainAnneeTexte,
            'gainDetails' => $gainDetails,
            'legalForm' => $company->getLegalForm(),
        ]);
    }

    #[Route('/stats/ca/annuel', name: 'stats_ca_annuel')]
    public function caParAnnee(
        PaymentRepository $paymentRepository,
        SalesDocumentRepository $salesDocumentRepository,
        ExpenseRepository $expenseRepository,
        SupplierInvoiceRepository $supplierInvoiceRepository,
        ChartBuilderInterface $chartBuilder,
        Request $request,
        CompanySettings $settings,
        MadCurrencyConverter $currencyConverter
    ): Response {
        $company = $this->getUser()?->getCompany();
        if (!$company) {
            throw $this->createAccessDeniedException('Aucune entreprise associée à cet utilisateur.');
        }

        $anneeSelectionnee = $request->query->get('annee', date('Y'));
        $startDate = $settings->getDate($company, CompanySettings::KEY_ACTIVITY_START_DATE, new \DateTimeImmutable('2017-01-01'));
        $anneeDebut = (int) $startDate->format('Y');
        $anneesDisponibles = range($anneeDebut, date('Y'));

        $payments = $paymentRepository->findPaymentsForReports($company);
        $revenusParClient = [];
        $totauxParDevise = [];

        foreach ($payments as $payment) {
            $paymentDate = $payment->getDate();
            if (!$paymentDate) continue;

            if ($paymentDate < $startDate) continue;

            $year = $paymentDate->format('Y');
            if ($year != $anneeSelectionnee) continue;

            $salesDocument = $payment->getSalesDocument();
            $project = $salesDocument?->getProject();

            $client = $salesDocument?->getClient() ?? $project?->getClient();
            if (!$client) continue;

            $devise = $client->getCurrency() ?? $project?->getCurrency() ?? 'EUR';
            $key = $client->getName() . ' (' . $devise . ')';

            $amount = $this->getReportAmount($payment, $company->getLegalForm() === 'SARL_AU');
            $revenusParClient[$key] = ($revenusParClient[$key] ?? 0) + $amount;
            $totauxParDevise[$devise] = ($totauxParDevise[$devise] ?? 0) + $amount;
        }

        $chart = null;
        if ($revenusParClient) {
            $chart = $chartBuilder->createChart(Chart::TYPE_PIE);
            $chart->setData([
                'labels' => array_keys($revenusParClient),
                'datasets' => [[
                    'label' => 'CA ' . $anneeSelectionnee,
                    'backgroundColor' => ['#4ade80', '#60a5fa', '#facc15', '#f87171'],
                    'data' => array_values($revenusParClient),
                ]],
            ]);
            $chart->setOptions([
                'maintainAspectRatio' => false,
                'plugins' => ['legend' => ['position' => 'right']],
            ]);
        }

        $fmt = new NumberFormatter('fr_FR', NumberFormatter::DECIMAL);
        $fmt->setAttribute(NumberFormatter::FRACTION_DIGITS, 2);

        $taxImpotRate = $settings->getFloat($company, CompanySettings::KEY_TAX_IMPOT_RATE, 0.01);
        $taxImpotRatePercent = $taxImpotRate * 100;
        $taxImpotRateLabel = rtrim(rtrim($fmt->format($taxImpotRatePercent), '0'), ',');

        $impotsAffichage = [];
        foreach ($totauxParDevise as $devise => $montant) {
            $impotsAffichage[] = $fmt->format($montant * $taxImpotRate) . ' ' . $devise;
        }
        $impotsTexte = $impotsAffichage ? implode(' • ', $impotsAffichage) : '0';

        $estimatedResultBeforeIsTexte = null;
        $estimatedIsTexte = null;
        $estimatedResultAfterIsTexte = null;
        if ($company->getLegalForm() === 'SARL_AU') {
            $defaultExchangeRateToMad = $settings->getFloat(
                $company,
                CompanySettings::KEY_DEFAULT_EXCHANGE_RATE_TO_MAD,
                11.08
            );
            $caHtMad = 0.0;
            foreach ($payments as $payment) {
                $paymentDate = $payment->getDate();
                if (!$paymentDate || $paymentDate < $startDate || $paymentDate->format('Y') !== $anneeSelectionnee) {
                    continue;
                }

                $salesDocument = $payment->getSalesDocument();
                $project = $salesDocument?->getProject();
                $client = $salesDocument?->getClient() ?? $project?->getClient();
                if (!$client) {
                    continue;
                }

                $sourceCurrency = $client->getCurrency() ?? $project?->getCurrency() ?? 'EUR';
                $amountHt = $this->getReportAmount($payment, true);
                $caHtMad += $currencyConverter->convert(
                    $amountHt,
                    $sourceCurrency,
                    $payment->getExchangeRateToMad(),
                    $defaultExchangeRateToMad
                );
            }

            $yearStart = new \DateTimeImmutable($anneeSelectionnee.'-01-01 00:00:00');
            $yearEnd = new \DateTimeImmutable($anneeSelectionnee.'-12-31 23:59:59');
            $expenseRows = $expenseRepository->createQueryBuilder('e')
                ->andWhere('e.company = :company')
                ->andWhere('e.spentAt >= :start')
                ->andWhere('e.spentAt <= :end')
                ->setParameter('company', $company)
                ->setParameter('start', $yearStart)
                ->setParameter('end', $yearEnd)
                ->getQuery()
                ->getResult();

            $chargesMad = 0.0;
            foreach ($expenseRows as $expense) {
                $chargesMad += $currencyConverter->convert(
                    (float) $expense->getAmount(),
                    $expense->getCurrency(),
                    $expense->getExchangeRateToMad(),
                    $defaultExchangeRateToMad
                );
            }

            $estimatedResultBeforeIs = $caHtMad - $chargesMad;
            $estimatedIs = max(0.0, $estimatedResultBeforeIs * $taxImpotRate);
            $estimatedResultAfterIs = $estimatedResultBeforeIs - $estimatedIs;
            $estimatedResultBeforeIsTexte = $fmt->format($estimatedResultBeforeIs).' MAD';
            $estimatedIsTexte = $fmt->format($estimatedIs).' MAD';
            $estimatedResultAfterIsTexte = $fmt->format($estimatedResultAfterIs).' MAD';
        }

        $totauxParDeviseGlobal = [];
        $totauxParDeviseGlobalExternes = [];
        foreach ($payments as $payment) {
            $paymentDate = $payment->getDate();
            if (!$paymentDate) continue;

            if ($paymentDate < $startDate) continue;

            $salesDocument = $payment->getSalesDocument();
            $project = $salesDocument?->getProject();

            $client = $salesDocument?->getClient() ?? $project?->getClient();
            if (!$client) continue;

            $devise = $client->getCurrency() ?? $project?->getCurrency() ?? 'EUR';

            $totauxParDeviseGlobal[$devise] =
                ($totauxParDeviseGlobal[$devise] ?? 0)
                + $this->getReportAmount($payment, $company->getLegalForm() === 'SARL_AU');

            if ($salesDocument && $salesDocument->isExternalInvoice()) {
                $totauxParDeviseGlobalExternes[$devise] =
                    ($totauxParDeviseGlobalExternes[$devise] ?? 0)
                    + $this->getReportAmount($payment, $company->getLegalForm() === 'SARL_AU');
            }
        }

        $caGlobalAffichage = [];
        foreach ($totauxParDeviseGlobal as $devise => $montant) {
            $caGlobalAffichage[] = $fmt->format($montant) . ' ' . $devise;
        }
        $caGlobalTexte = $caGlobalAffichage ? implode(' • ', $caGlobalAffichage) : '0';

        $caGlobalExternesAffichage = [];
        foreach ($totauxParDeviseGlobalExternes as $devise => $montant) {
            $caGlobalExternesAffichage[] = $fmt->format($montant) . ' ' . $devise;
        }
        $caGlobalExternesTexte =
            $caGlobalExternesAffichage ? implode(' • ', $caGlobalExternesAffichage) : '0';

        $caAnneeAffichage = [];
        foreach ($totauxParDevise as $devise => $montant) {
            $caAnneeAffichage[] = $fmt->format($montant) . ' ' . $devise;
        }
        $caAnneeTexte = $caAnneeAffichage ? implode(' • ', $caAnneeAffichage) : '0';

        $anneePrecedente = (int) $anneeSelectionnee - 1;
        $totauxParDeviseN1 = [];
        foreach ($payments as $payment) {
            $paymentDate = $payment->getDate();
            if (!$paymentDate) continue;

            if ($paymentDate < $startDate) continue;

            $year = $paymentDate->format('Y');
            if ($year != $anneePrecedente) continue;

            $salesDocument = $payment->getSalesDocument();
            $project = $salesDocument?->getProject();

            $client = $salesDocument?->getClient() ?? $project?->getClient();
            if (!$client) continue;

            $devise = $client->getCurrency() ?? $project?->getCurrency() ?? 'EUR';
            $totauxParDeviseN1[$devise] =
                ($totauxParDeviseN1[$devise] ?? 0)
                + $this->getReportAmount($payment, $company->getLegalForm() === 'SARL_AU');
        }

        $caAnneePrecedenteAffichage = [];
        foreach ($totauxParDeviseN1 as $devise => $montant) {
            $caAnneePrecedenteAffichage[] = $fmt->format($montant) . ' ' . $devise;
        }
        $caAnneePrecedenteTexte =
            $caAnneePrecedenteAffichage ? implode(' • ', $caAnneePrecedenteAffichage) : '0';

        $vatReport = [];
        if ($company->getLegalForm() === 'SARL_AU') {
            $yearStart = new \DateTimeImmutable($anneeSelectionnee.'-01-01 00:00:00');
            $yearEnd = $yearStart->modify('+1 year');
            $quarterLabels = [
                'T1' => 'Janv - Mars',
                'T2' => 'Avril - Juin',
                'T3' => 'Juil - Sept',
                'T4' => 'Oct - Déc',
            ];

            foreach ($quarterLabels as $quarter => $label) {
                $vatReport[$quarter] = [
                    'label' => $label,
                    'collected' => [],
                    'recoverable' => [],
                    'net' => [],
                ];
            }

            foreach ($paymentRepository->findPaymentsForBillingComparison($company, $yearStart, $yearEnd) as $payment) {
                $invoice = $payment->getSalesDocument();
                if (!$invoice) {
                    continue;
                }

                $quarter = 'T'.(int) ceil((int) $payment->getDate()->format('m') / 3);
                $currency = $invoice->getResolvedCurrency();
                $invoiceTotalTtc = $invoice->getTotalTTC();
                $invoiceVatAmount = max(0.0, $invoiceTotalTtc - $invoice->getTotalHT());
                $paidAmount = min((float) $payment->getAmount(), $invoiceTotalTtc);
                $vatAmount = $invoiceTotalTtc > 0.0
                    ? $paidAmount * ($invoiceVatAmount / $invoiceTotalTtc)
                    : 0.0;
                $vatReport[$quarter]['collected'][$currency] =
                    ($vatReport[$quarter]['collected'][$currency] ?? 0.0) + $vatAmount;
            }

            foreach ($expenseRepository->findExpensesForVatReport($company, $yearStart, $yearEnd) as $expense) {
                $paidAt = $expense->getPaidAt();
                if (!$paidAt) {
                    continue;
                }

                $quarter = 'T'.(int) ceil((int) $paidAt->format('m') / 3);
                $currency = $expense->getCurrency();
                $expenseAmount = (float) $expense->getAmount();
                $paidAmount = (float) $expense->getPaidAmount();
                $paymentRatio = $expenseAmount > 0.0
                    ? min(1.0, $paidAmount / $expenseAmount)
                    : 0.0;
                $vatReport[$quarter]['recoverable'][$currency] =
                    ($vatReport[$quarter]['recoverable'][$currency] ?? 0.0)
                    + ((float) $expense->getRecoverableVatAmount() * $paymentRatio);
            }

            foreach ($supplierInvoiceRepository->createCompanyQueryBuilder($company)
                ->andWhere('i.issueDate >= :vatStart')
                ->andWhere('i.issueDate < :vatEnd')
                ->andWhere('i.vatAmount > 0')
                ->setParameter('vatStart', $yearStart)
                ->setParameter('vatEnd', $yearEnd)
                ->getQuery()
                ->getResult() as $supplierInvoice) {
                $issueDate = $supplierInvoice->getIssueDate();
                $quarter = 'T'.(int) ceil((int) $issueDate->format('m') / 3);
                $currency = $supplierInvoice->getCurrency();
                $vatReport[$quarter]['recoverable'][$currency] =
                    ($vatReport[$quarter]['recoverable'][$currency] ?? 0.0)
                    + (float) $supplierInvoice->getVatAmount();
            }

            foreach ($vatReport as &$quarterData) {
                $currencies = array_unique(array_merge(
                    array_keys($quarterData['collected']),
                    array_keys($quarterData['recoverable'])
                ));
                foreach ($currencies as $currency) {
                    $quarterData['net'][$currency] =
                        ($quarterData['collected'][$currency] ?? 0.0)
                        - ($quarterData['recoverable'][$currency] ?? 0.0);
                }
            }
            unset($quarterData);
        }

        return $this->render('stats/annuels.html.twig', [
            'chart' => $chart,
            'impotsTexte' => $impotsTexte,
            'taxImpotRateLabel' => $taxImpotRateLabel,
            'annees' => $anneesDisponibles,
            'anneeSelectionnee' => $anneeSelectionnee,
            'caAnneeTexte' => $caAnneeTexte,
            'caGlobalTexte' => $caGlobalTexte,
            'caGlobalExternesTexte' => $caGlobalExternesTexte,
            'caAnneePrecedenteTexte' => $caAnneePrecedenteTexte,
            'legalForm' => $company->getLegalForm(),
            'vatReport' => $vatReport,
            'estimatedResultBeforeIsTexte' => $estimatedResultBeforeIsTexte,
            'estimatedIsTexte' => $estimatedIsTexte,
            'estimatedResultAfterIsTexte' => $estimatedResultAfterIsTexte,
        ]);
    }

    private function getReportAmount(\App\Entity\Payment $payment, bool $sarlMode): float
    {
        $amountTtc = (float) $payment->getAmount();
        if (!$sarlMode) {
            return $amountTtc;
        }

        $invoice = $payment->getSalesDocument();
        if (!$invoice || $invoice->getTotalTTC() <= 0.0) {
            return $amountTtc;
        }

        return $amountTtc * ($invoice->getTotalHT() / $invoice->getTotalTTC());
    }
}
