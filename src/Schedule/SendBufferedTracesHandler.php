<?php

declare(strict_types=1);

namespace Perfbase\Symfony\Schedule;

use Perfbase\Symfony\Buffer\Sender;
use Perfbase\Symfony\Buffer\Sending;

class SendBufferedTracesHandler
{
    private Sending $sending;

    public function __construct(Sending $sending)
    {
        $this->sending = $sending;
    }

    public function __invoke(SendBufferedTraces $message): void
    {
        $buffer = $this->sending->buffer();

        // A failure is logged by the sender; the next run is the retry.
        if ($buffer !== null) {
            (new Sender($this->sending))->run($buffer);
        }
    }
}
