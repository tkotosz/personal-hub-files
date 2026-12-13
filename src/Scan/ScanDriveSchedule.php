<?php

declare(strict_types=1);

namespace App\Scan;

use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

/** Every hour the worker scans the hub's Drive folder for what the owner changed there by hand. */
#[AsSchedule('drive')]
final class ScanDriveSchedule implements ScheduleProviderInterface
{
    public function getSchedule(): Schedule
    {
        return (new Schedule())->add(RecurringMessage::every('1 hour', new ScanDrive()));
    }
}
