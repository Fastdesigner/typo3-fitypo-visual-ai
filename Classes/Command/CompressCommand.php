<?php

declare(strict_types=1);

namespace Fastdesign\FicmsMedia\Command;

use Fastdesign\FicmsMedia\Media\Compression;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\CMS\Core\Core\Bootstrap;

#[AsCommand(name: 'ficms-media:compress', description: 'Exchange one TYPO3 job with the authenticated fiCompress worker.')]
final class CompressCommand extends Command
{
    public function __construct(private readonly Compression $compression)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('action', InputArgument::REQUIRED)
            ->addArgument('job', InputArgument::OPTIONAL)
            ->addArgument('claim', InputArgument::OPTIONAL);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        Bootstrap::initializeBackendAuthentication();
        $action = $input->getArgument('action');
        if ($action === 'claim') {
            $output->writeln(json_encode($this->compression->claim(), JSON_THROW_ON_ERROR));
            return self::SUCCESS;
        }
        $job = filter_var($input->getArgument('job'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $claim = filter_var($input->getArgument('claim'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$job || !$claim) {
            return self::INVALID;
        }
        if ($action === 'finish') {
            $bytes = stream_get_contents(STDIN, Compression::MAX_BYTES + 1);
            $this->compression->finish($job, $claim, (string)$bytes);
        } elseif ($action === 'fail') {
            $this->compression->fail($job, $claim);
        } else {
            return self::INVALID;
        }
        return self::SUCCESS;
    }
}
