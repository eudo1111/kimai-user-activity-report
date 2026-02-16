<?php

namespace KimaiPlugin\UserActivityReportBundle\EventSubscriber;

use App\Event\ReportingEvent;
use App\Reporting\Report;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final class ReportingSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly AuthorizationCheckerInterface $security)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            ReportingEvent::class => ['onReporting'],
        ];
    }

    public function onReporting(ReportingEvent $event): void
    {
        $auth = $this->security;

        if (!$auth->isGranted('view_other_reporting')) {
            return;
        }

        $event->addReport(new Report('user_monthly_activity', 'report_customer_monthly_activity', 'report_user_monthly_activity', 'users'));
        $event->addReport(new Report('user_monthly_activity_grouped', 'report_customer_monthly_activity_grouped', 'report_user_monthly_activity_grouped', 'users'));
    }
}