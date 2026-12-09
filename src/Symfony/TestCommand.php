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
        $results = SelfTest::run($this->client);
        if ($input->getOption('json') === true) {
            $output->writeln((string) json_encode($results, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));
        } else {
            foreach ($results as $result) {
                $output->writeln(match ($result['ok']) {
                    true => '<info>ok</info>   ', false => '<error>fail</error> ', null => '<comment>off</comment>  '
                }.str_pad($result['signal'], 6).$result['detail']);
            }
        }

        return \in_array(false, array_column($results, 'ok'), true) ? Command::FAILURE : Command::SUCCESS;
    }
}
