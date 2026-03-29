<?php

namespace KimaiPlugin\UserActivityReportBundle\Controller;

use App\Controller\AbstractController;
use App\Export\Spreadsheet\Writer\BinaryFileResponseWriter;
use App\Export\Spreadsheet\Writer\XlsxWriter;
use App\Reporting\MonthlyUserList\MonthlyUserList;
use App\Repository\ActivityRepository;
use App\Repository\Query\TimesheetStatisticQuery;
use App\Repository\Query\UserQuery;
use App\Repository\Query\VisibilityInterface;
use App\Repository\UserRepository;
use App\Timesheet\TimesheetStatisticService;
use KimaiPlugin\UserActivityReportBundle\Form\MonthlyUserListFormWithDecimalOption;
use PhpOffice\PhpSpreadsheet\Reader\Html;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route(path: '/reporting/customer/monthly_activities')]
#[IsGranted('report:customer')]
final class CustomerMonthlyActivityController extends AbstractController
{
    /** Activity name → display group name (combine these activities under one column). */
    private const ACTIVITY_GROUP_MAP = [
        '00 - Direktkontakt' => 'Stundenlohn extern 62.-',
        '10 - Fallbezogene Arbeit' => 'Stundenlohn extern 62.-',
        '20 - Fahrzeit' => 'Stundenlohn extern 30.-',
    ];

    #[Route(path: '/view', name: 'report_customer_monthly_activity', methods: ['GET', 'POST'])]
    public function report(
        Request $request,
        TimesheetStatisticService $statisticService,
        UserRepository $userRepository,
        ActivityRepository $activityRepository,
    ): Response {
        return $this->render(
            '@UserActivityReport/monthly_activities.html.twig',
            $this->getData($request, $statisticService, $userRepository, $activityRepository)
        );
    }

    #[Route(path: '/export', name: 'report_customer_monthly_activity_export', methods: ['GET', 'POST'])]
    public function export(
        Request $request,
        TimesheetStatisticService $statisticService,
        UserRepository $userRepository,
        ActivityRepository $activityRepository,
    ): Response {
        return $this->excelFromTwigView(
            '@UserActivityReport/monthly_activities_export.html.twig',
            $this->getData($request, $statisticService, $userRepository, $activityRepository),
            'kimai-export-user-activity'
        );
    }

    #[Route(path: '/reporting/customer/monthly_activities_grouped/view', name: 'report_customer_monthly_activity_grouped', methods: ['GET', 'POST'])]
    public function reportGrouped(
        Request $request,
        TimesheetStatisticService $statisticService,
        UserRepository $userRepository,
        ActivityRepository $activityRepository,
    ): Response {
        $data = $this->getData($request, $statisticService, $userRepository, $activityRepository);
        $data['export_route'] = 'report_customer_monthly_activity_grouped_export';
        $data['report_title'] = 'report_user_monthly_activity_grouped';
        $data = $this->buildGroupedData($data);

        return $this->render('@UserActivityReport/monthly_activities_grouped.html.twig', $data);
    }

    #[Route(path: '/reporting/customer/monthly_activities_grouped/export', name: 'report_customer_monthly_activity_grouped_export', methods: ['GET', 'POST'])]
    public function exportGrouped(
        Request $request,
        TimesheetStatisticService $statisticService,
        UserRepository $userRepository,
        ActivityRepository $activityRepository,
    ): Response {
        $data = $this->buildGroupedData(
            $this->getData($request, $statisticService, $userRepository, $activityRepository)
        );

        return $this->excelFromTwigView(
            '@UserActivityReport/monthly_activities_grouped_export.html.twig',
            $data,
            'kimai-export-user-activity-grouped'
        );
    }

    private function getData(
        Request $request,
        TimesheetStatisticService $statisticService,
        UserRepository $userRepository,
        ActivityRepository $activityRepository,
    ): array {
        $currentUser = $this->getUser();
        $dateTimeFactory = $this->getDateTimeFactory();

        $values = new MonthlyUserList();
        $values->setDate($dateTimeFactory->getStartOfMonth());

        $form = $this->createFormForGetRequest(MonthlyUserListFormWithDecimalOption::class, $values, [
            'timezone' => $dateTimeFactory->getTimezone()->getName(),
            'start_date' => $values->getDate(),
        ]);
        $form->submit($request->query->all(), false);

        $query = new UserQuery();
        $query->setVisibility(VisibilityInterface::SHOW_BOTH);
        $query->setSystemAccount(false);
        $query->setCurrentUser($currentUser);

        if ($form->isSubmitted() && $form->isValid()) {
            if ($values->getTeam() !== null) {
                $query->setSearchTeams([$values->getTeam()]);
            }
        } else {
            $values->setDate($dateTimeFactory->getStartOfMonth());
        }

        $allUsers = $userRepository->getUsersForQuery($query);

        $start = $values->getDate() ?? $dateTimeFactory->getStartOfMonth();
        $start->modify('first day of 00:00:00');
        $end = clone $start;
        $end->modify('last day of 23:59:59');

        $usersById = [];
        foreach ($allUsers as $u) {
            $usersById[(string) $u->getId()] = $u;
        }

        $activityTotals = [];
        $hasData = true;

        if (!empty($allUsers)) {
            $statsQuery = new TimesheetStatisticQuery($start, $end, $allUsers);
            if ($values->getProject() !== null) {
                $statsQuery->setProject($values->getProject());
            }

            // Newer Kimai expects TimesheetStatisticQuery; older uses (begin, end, users).
            try {
                $grouped = $statisticService->getDailyStatisticsGrouped($statsQuery);
            } catch (\TypeError) {
                $grouped = $statisticService->getDailyStatisticsGrouped($start, $end, $allUsers);
            }

            $selectedProjectId = $values->getProject() !== null
                ? (string) $values->getProject()->getId()
                : null;

            foreach ($grouped as $uid => $projects) {
                foreach ($projects as $projectData) {
                    if ($selectedProjectId !== null && (string) $projectData['project'] !== $selectedProjectId) {
                        continue;
                    }
                    foreach ($projectData['activities'] as $aid => $activityData) {
                        if (!isset($activityTotals[$aid])) {
                            $activityTotals[$aid] = [
                                'activity' => $aid,
                                'perUser' => [],
                                'duration' => 0,
                                'rate' => 0.0,
                                'internalRate' => 0.0,
                            ];
                        }
                        $days = $activityData['data'];
                        $totalDuration = 0;
                        $totalRate = 0.0;
                        $totalInternal = 0.0;
                        foreach ($days->getDays() as $day) {
                            $totalDuration += $day->getTotalDuration();
                            $totalRate += $day->getTotalRate();
                            $totalInternal += $day->getTotalInternalRate();
                        }
                        if (!isset($activityTotals[$aid]['perUser'][$uid])) {
                            $activityTotals[$aid]['perUser'][$uid] = [
                                'duration' => 0,
                                'rate' => 0.0,
                                'internalRate' => 0.0,
                            ];
                        }
                        $activityTotals[$aid]['perUser'][$uid]['duration'] += $totalDuration;
                        $activityTotals[$aid]['perUser'][$uid]['rate'] += $totalRate;
                        $activityTotals[$aid]['perUser'][$uid]['internalRate'] += $totalInternal;
                        $activityTotals[$aid]['duration'] += $totalDuration;
                        $activityTotals[$aid]['rate'] += $totalRate;
                        $activityTotals[$aid]['internalRate'] += $totalInternal;
                    }
                }
            }
        } else {
            $hasData = false;
        }

        $activityIds = array_keys($activityTotals);
        $activities = [];
        if (!empty($activityIds)) {
            foreach ($activityRepository->findBy(['id' => $activityIds]) as $activity) {
                $activities[(string) $activity->getId()] = $activity;
            }
        }

        $userIdsWithData = [];
        foreach ($activityTotals as $totals) {
            foreach (array_keys($totals['perUser']) as $uid) {
                $userIdsWithData[$uid] = true;
            }
        }
        $usersWithData = [];
        foreach (array_keys($userIdsWithData) as $uid) {
            if (isset($usersById[$uid])) {
                $usersWithData[] = $usersById[$uid];
            }
        }

        return [
            'report_title' => 'report_user_monthly_activity',
            'export_route' => 'report_customer_monthly_activity_export',
            'form' => $form->createView(),
            'date' => $start,
            'sumType' => $values->getSumType(),
            'users' => $usersWithData,
            'usersById' => $usersById,
            'activities' => $activities,
            'activityTotals' => $activityTotals,
            'hasData' => $hasData,
            'decimal' => $values->isDecimal(),
        ];
    }

    /**
     * Same-name activities combined; special mapping for 00/10 → 62.- and 20 → 30.-
     */
    private function buildGroupedData(array $data): array
    {
        $activityTotals = $data['activityTotals'] ?? [];
        $activities = $data['activities'] ?? [];

        $groupedTotals = [];
        foreach ($activityTotals as $aid => $totals) {
            $activity = $activities[$aid] ?? null;
            $name = $activity !== null ? $activity->getName() : (string) $aid;
            $groupKey = self::ACTIVITY_GROUP_MAP[$name] ?? $name;

            if (!isset($groupedTotals[$groupKey])) {
                $groupedTotals[$groupKey] = [
                    'perUser' => [],
                    'duration' => 0,
                    'rate' => 0.0,
                    'internalRate' => 0.0,
                ];
            }

            foreach ($totals['perUser'] as $uid => $cell) {
                if (!isset($groupedTotals[$groupKey]['perUser'][$uid])) {
                    $groupedTotals[$groupKey]['perUser'][$uid] = [
                        'duration' => 0,
                        'rate' => 0.0,
                        'internalRate' => 0.0,
                    ];
                }
                $groupedTotals[$groupKey]['perUser'][$uid]['duration'] += $cell['duration'] ?? 0;
                $groupedTotals[$groupKey]['perUser'][$uid]['rate'] += $cell['rate'] ?? 0.0;
                $groupedTotals[$groupKey]['perUser'][$uid]['internalRate'] += $cell['internalRate'] ?? 0.0;
            }
            $groupedTotals[$groupKey]['duration'] += $totals['duration'] ?? 0;
            $groupedTotals[$groupKey]['rate'] += $totals['rate'] ?? 0.0;
            $groupedTotals[$groupKey]['internalRate'] += $totals['internalRate'] ?? 0.0;
        }

        $priority = ['Stundenlohn extern 62.-', 'Stundenlohn extern 30.-'];
        $keys = array_keys($groupedTotals);
        $rest = array_values(array_diff($keys, $priority));
        sort($rest);

        $data['groupOrder'] = array_values(array_merge(array_intersect($priority, $keys), $rest));
        $data['groupedTotals'] = $groupedTotals;

        return $data;
    }

    private function excelFromTwigView(string $template, array $data, string $exportFilenamePrefix): Response
    {
        $content = $this->renderView($template, $data);
        $reader = new Html();
        $spreadsheet = $reader->loadFromString($content);
        $writer = new BinaryFileResponseWriter(new XlsxWriter(), $exportFilenamePrefix);

        return $writer->getFileResponse($spreadsheet);
    }
}
