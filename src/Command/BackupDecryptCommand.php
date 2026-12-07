<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Backup;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** Zum Zurückspielen: entschlüsselt eine Sicherung als SQL (Ausgabe in eine Datei umleiten und in die Datenbank einspielen). */
#[AsCommand(name: 'workspace:backup:decrypt', description: 'Entschlüsselt eine Sicherung und gibt das SQL aus')]
final class BackupDecryptCommand extends Command
{
    public function __construct(private readonly Backup $backup)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('file', InputArgument::OPTIONAL, 'Datei der Sicherung; ohne Angabe die neueste');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $file = (string) ($input->getArgument('file') ?: ($this->backup->list()[0] ?? ''));
        if (!is_file($file)) {
            $output->writeln('<error>Keine Sicherung gefunden.</error>');

            return Command::FAILURE;
        }
        $output->write($this->backup->decrypt($file), false, OutputInterface::OUTPUT_RAW);

        return Command::SUCCESS;
    }
}
