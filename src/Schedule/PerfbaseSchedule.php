<?php

declare(strict_types=1);

namespace Perfbase\Symfony\Schedule;

use Perfbase\Symfony\Buffer\Sending;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

/**
 * Run with `messenger:consume scheduler_perfbase`. It has no lock on purpose:
 * in file mode each server must send its own files.
 */
class PerfbaseSchedule implements ScheduleProviderInterface
{
    private Sending $sending;

    private ?Schedule $schedule = null;

    public function __construct(Sending $sending)
    {
        $this->sending = $sending;
    }

    public function getSchedule(): Schedule
    {
        if ($this->schedule === null) {
            $this->schedule = new Schedule();
            $minutes = $this->sending->everyMinutes();
            if ($minutes > 0 && $this->sending->mode() !== Sending::SYNC) {
                $this->schedule->add(RecurringMessage::every($minutes * 60, new SendBufferedTraces()));
            }
        }

        return $this->schedule;
    }
}
