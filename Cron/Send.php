<?php
declare(strict_types=1);

namespace MageDock\Notifications\Cron;

use MageDock\Notifications\Model\Sender;

class Send
{
    public function __construct(private readonly Sender $sender)
    {
    }

    public function execute(): void
    {
        $this->sender->run();
    }
}
