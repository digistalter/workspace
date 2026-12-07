<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Invitation;
use App\Entity\Member;
use App\Entity\MemberSession;
use App\Service\Codes;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Notfall: Passwort und Zwei-Faktor einer Person zurücksetzen. Nur mit Zugang zum Server möglich. */
#[AsCommand(name: 'workspace:admin-reset', description: 'Setzt Passwort und Zwei-Faktor zurück und erzeugt einen neuen Einrichtungslink')]
final class AdminResetCommand extends Command
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly Connection $db)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('login', InputArgument::REQUIRED, 'Benutzername')
            ->addOption('url', null, InputOption::VALUE_REQUIRED, 'Adresse des Workspace, z. B. https://workspace.example.de', '');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $m = $this->em->getRepository(Member::class)->findOneBy(['login' => mb_strtolower((string) $input->getArgument('login'))]);
        if (!$m instanceof Member) {
            $io->error('Diesen Benutzernamen gibt es nicht.');

            return Command::FAILURE;
        }
        foreach ($this->em->getRepository(MemberSession::class)->findBy(['member' => $m]) as $s) {
            $this->db->executeStatement('DELETE FROM sessions WHERE sess_id = ?', [$s->getSessionId()]);
            $this->em->remove($s);
        }
        $this->db->executeStatement('DELETE FROM rememberme_token WHERE username = ?', [$m->getLogin()]);
        $m->setPassword('!');
        $m->setTotpSecret(null);
        $m->setBackupCodes([]);
        $token = Codes::token();
        $this->em->persist(new Invitation($m->getName(), $m->getColor(), $m->getRole(), $token, $m));
        $this->em->flush();
        $io->success('Zugang zurückgesetzt. Neuer Einrichtungslink (7 Tage gültig):');
        $io->writeln(rtrim((string) $input->getOption('url'), '/').'/einladung/'.$token);

        return Command::SUCCESS;
    }
}
