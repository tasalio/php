<?php

namespace App\MessageHandler;

use App\Message\E2eMessage;
use App\Message\E2eTask;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Tasalio\Client;

final class E2eHandlers
{
    public function __construct(private readonly Client $tasalio, private readonly LoggerInterface $logger)
    {
    }

    #[AsMessageHandler]
    public function message(E2eMessage $message): void
    {
        $this->logger->info('e2e job ran', ['id' => $message->id]);
        $this->tasalio->track('e2e_job_ran', ['id' => $message->id]);
    }

    #[AsMessageHandler]
    public function task(E2eTask $task): void
    {
        $this->logger->info('e2e scheduled task ran');
    }
}
