<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\AuditEntry;
use App\Entity\Member;
use App\Entity\MemberSession;
use App\Service\Agent;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Auskunft nach DSGVO (Art. 15 und 20): alle Daten einer Person als JSON.
 * Die Oberfläche hat bewusst keinen Export; der Betreiber erzeugt die Auskunft auf Anfrage auf dem Server.
 * Mit den späteren Etappen kommen Kalender, Kontakte und Arbeitsorte dazu.
 */
#[AsCommand(name: 'workspace:auskunft', description: 'Gibt alle gespeicherten Daten einer Person als JSON aus')]
final class DataExportCommand extends Command
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('login', InputArgument::REQUIRED, 'Benutzername');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $m = $this->em->getRepository(Member::class)->findOneBy(['login' => mb_strtolower((string) $input->getArgument('login'))]);
        if (!$m instanceof Member) {
            $output->writeln('<error>Diesen Benutzernamen gibt es nicht.</error>');

            return Command::FAILURE;
        }
        $data = [
            'erstellt' => date(DATE_ATOM),
            'person' => [
                'name' => $m->getName(), 'benutzername' => $m->getLogin(), 'farbe' => $m->getColor(), 'rolle' => $m->getRole(),
                'angelegt' => $m->getCreatedAt()->format(DATE_ATOM), 'zuletzt_aktiv' => $m->getLastActiveAt()?->format(DATE_ATOM),
                'urlaubstage_pro_jahr' => $m->getVacationDays(), 'resturlaub' => $m->getCarryOver(),
                'signatur' => $m->getSignature(), 'eigenes_bild' => null !== $m->getAvatar(), 'arbeitstage' => $m->getWorkdays(), 'homeoffice_tage' => $m->getHomeofficeDays(),
                'zwei_faktor' => $m->hasTotp() ? 'eingerichtet' : 'nicht eingerichtet', 'notfallcodes_uebrig' => $m->countBackupCodes(),
            ],
            'notizen' => array_map(static fn (\App\Entity\Note $n) => ['titel' => $n->getTitle(), 'text' => \App\Notes\NoteContent::text($n->getBody()), 'fuer_alle' => $n->isSharedAll(), 'angelegt' => $n->getCreatedAt()->format(DATE_ATOM), 'geaendert' => $n->getUpdatedAt()->format(DATE_ATOM)], $this->em->getRepository(\App\Entity\Note::class)->findBy(['owner' => $m], ['id' => 'ASC'])),
            'angemeldete_geraete' => array_map(static fn (MemberSession $s) => ['geraet' => Agent::label($s->getAgent()), 'seit' => $s->getCreatedAt()->format(DATE_ATOM), 'zuletzt' => $s->getLastSeen()->format(DATE_ATOM)], $this->em->getRepository(MemberSession::class)->findBy(['member' => $m])),
            'protokoll' => array_map(static fn (AuditEntry $e) => ['ereignis' => $e->getEvent(), 'angabe' => $e->getDetail(), 'geraet' => Agent::label($e->getAgent()), 'adresse' => $e->getIp(), 'zeit' => $e->getCreatedAt()->format(DATE_ATOM)], $this->em->getRepository(AuditEntry::class)->findBy(['member' => $m], ['createdAt' => 'ASC'])),
        ];
        $output->writeln((string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return Command::SUCCESS;
    }
}
