<?php

declare(strict_types=1);

namespace Tasalio\Symfony;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Tasalio\Client;
use Tasalio\Internal\SelfTest;

/** @internal wired up by the bundle or the service provider */
final class TestCommand extends Command
{
    public function __construct(private readonly Client $client)
    {
        parent::__construct('tasalio:test');
    }

    protected function configure(): void
    {
        $this->setDescription('Send a test error, event, log line and span to Tasalio, and say which arrived')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print the answer as JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $key = $_SERVER['TASALIO_KEY'] ?? $_ENV['TASALIO_KEY'] ?? getenv('TASALIO_KEY');
        $results = SelfTest::run($this->client, \is_string($key) ? $key : '');
        if ($input->getOption('json') === true) {
            $output->writeln((string) json_encode($results, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));
        } else {
            foreach ($results as $result) {
                $output->writeln(($result['ok'] ? '<info>ok</info>   ' : '<error>fail</error> ').str_pad($result['signal'], 6).$result['detail']);
            }
        }

        return array_filter($results, static fn (array $r): bool => !$r['ok']) === [] ? Command::SUCCESS : Command::FAILURE;
    }
}
