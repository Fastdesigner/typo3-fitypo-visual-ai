<?php

declare(strict_types=1);

namespace Fastdesign\FitypoMedia\Command;

use Fastdesign\FitypoMedia\Media\Reset;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'fitypo:reset', description: 'fiTypo vollständig zurücksetzen und die lokale Aktivierung entfernen')]
final class ResetCommand extends Command
{
    public function __construct(private readonly Reset $reset)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('force', null, InputOption::VALUE_NONE, 'Ohne Rückfrage zurücksetzen');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (!$input->getOption('force') && (!$input->isInteractive()
            || !$io->confirm('Alle fiTypo-Ergebnisse und die lokale Aktivierung entfernen? Zum Neustart wird ein neuer Freischaltcode benötigt.', false))) {
            return Command::FAILURE;
        }
        $result = $this->reset->run();
        $io->writeln(json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        if ($result['activation_removed']) {
            $io->writeln('Lokale Aktivierungsdatei system/fitypo-media.php entfernt. Für einen Neustart ist ein neuer Freischaltcode erforderlich.');
        }
        return $result['errors'] === [] ? Command::SUCCESS : Command::FAILURE;
    }
}
