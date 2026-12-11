<?php

declare(strict_types=1);

namespace App\Command;

use App\Calendar\VacationCounter;
use App\Entity\Event;
use App\Entity\EventAttendee;
use App\Entity\MailAccount;
use App\Entity\MailThreadState;
use App\Entity\Member;
use App\Entity\SharedAccess;
use App\Entity\Task;
use App\Mail\DemoGateway;
use App\Entity\WorkspaceSettings;
use App\Entity\Workplace;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/** Nur für die Entwicklung: legt ein Beispiel-Team mit Terminen für die aktuelle Woche an. */
#[AsCommand(name: 'workspace:demo', description: 'Legt Beispieldaten an (nur Entwicklung)')]
final class DemoDataCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly DemoGateway $demo,
        #[Autowire('%kernel.environment%')] private readonly string $env,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ('dev' !== $this->env) {
            $output->writeln('<error>Nur in der Entwicklung.</error>');

            return Command::FAILURE;
        }
        $repo = $this->em->getRepository(Member::class);
        $anna = $repo->findOneBy(['role' => Member::ROLE_ADMIN]) ?? throw new \RuntimeException('Erst installieren.');
        $state = $this->em->find(WorkspaceSettings::class, 1)?->getHolidayState() ?? '';
        $mk = function (string $name, string $login, string $color, array $workdays, array $ho, bool $details = true) use ($repo): Member {
            $m = $repo->findOneBy(['login' => $login]) ?? new Member($name, $login, $color);
            $m->setPassword($this->hasher->hashPassword($m, $login.'-passwort-123'));
            $m->setTotpSecret('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP');
            $m->setBackupCodes(\App\Service\Codes::backupCodes());
            $m->setWorkdays($workdays);
            $m->setHomeofficeDays($ho);
            $m->setShowDetails($details);
            $this->em->persist($m);

            return $m;
        };
        $ben = $mk('Ben Roth', 'ben', '#8a6a4f', [0, 1, 2, 3, 5], [3]);
        $clara = $mk('Clara Weiß', 'clara', '#5f8f3a', [0, 1, 2, 3, 4], [], false);
        $eva = $mk('Eva Brandt', 'eva', '#2a9db0', [0, 1, 2, 3, 4], [0, 4]);
        $anna->setVacationDays(30);
        $this->em->flush();
        $this->em->createQuery('DELETE FROM '.Event::class.' e')->execute();
        $this->em->createQuery('DELETE FROM '.Task::class.' t')->execute();
        $this->em->createQuery('DELETE FROM '.Workplace::class.' w')->execute();

        $mon = new \DateTimeImmutable('monday this week');
        $at = static fn (int $day, string $time) => new \DateTimeImmutable($mon->modify("+$day days")->format('Y-m-d').' '.$time);
        $ev = function (Member $o, string $kind, string $title, int $day, string $s, string $e, array $opt = []) use ($at): Event {
            $x = new Event($o, $kind, $title, $at($day, $s), $at($day, $e), false);
            if (isset($opt['loc'])) { $x->setLocation($opt['loc']); }
            if (isset($opt['travel'])) { $x->setTravel($opt['travel']); }
            if (isset($opt['private'])) { $x->setPrivate(true); }
            if (isset($opt['repeat'])) { $x->setRepeat($opt['repeat']); }
            $this->em->persist($x);
            // Arbeitsblock mit einer Aufgabe (fällig am Tag des Blocks), die Schritte darin gewählt
            if ('task' === $kind) {
                $t = new Task($o, $o, $title);
                $t->setSchedule('due', $at($day, '00:00'));
                $t->setItems(array_map(static fn ($i) => ['t' => $i['t']], $opt['tasks'] ?? []));
                foreach ($opt['tasks'] ?? [] as $i => $item) {
                    if ($item['done']) { $t->check($i, true); }
                }
                $this->em->persist($t);
                $p = new \App\Entity\BlockTask($x, $t, isset($opt['repeat']) ? $at($day, '00:00')->setTime(0, 0) : null);
                $p->setSteps(array_column($t->getItems(), 'id'));
                $this->em->persist($p);
            }

            return $x;
        };
        $ev($anna, 'event', 'Kundentermin Möller', 0, '08:30', '09:30', ['loc' => 'Möller Bau, Industriestraße 4', 'travel' => 30]);
        $ev($anna, 'task', 'Wochenabschluss', 0, '15:00', '17:00', ['tasks' => [['t' => 'Rechnungen prüfen', 'done' => true], ['t' => 'Belege ablegen', 'done' => true], ['t' => 'Mails aufräumen', 'done' => false], ['t' => 'Woche planen', 'done' => false]], 'repeat' => 'weekly']);
        $ev($anna, 'event', 'Planung Q1', 1, '10:00', '12:00', ['loc' => 'Videolink']);
        $ev($anna, 'event', 'Arzttermin', 3, '10:30', '11:30', ['loc' => 'Praxis Dr. Berg', 'private' => true]);
        $ev($ben, 'event', 'Jour fixe Vertrieb', 2, '16:00', '17:00', ['loc' => 'Besprechungsraum', 'repeat' => 'weekly']);
        $ev($ben, 'event', 'Netzwerktreffen', 3, '19:30', '21:00', ['loc' => 'IHK']);
        $ev($clara, 'event', 'Fotoshooting', 2, '14:00', '16:30', ['loc' => 'Studio']);
        $ev($eva, 'task', 'Druckfreigabe Flyer', 1, '13:00', '14:00', ['tasks' => [['t' => 'Korrektur', 'done' => true], ['t' => 'Freigabe', 'done' => false]]]);
        $team = $ev($anna, 'event', 'Teamfoto für die Webseite', 4, '14:00', '15:00', ['loc' => 'Fotostudio Licht']);
        $this->em->flush();
        $a = new EventAttendee($team, $ben);
        $a->setStatus('yes');
        $a->setSeen(true);
        $this->em->persist($a);
        $this->em->persist(new EventAttendee($team, $clara));
        $changed = $ev($ben, 'event', 'Angebot Wolf besprechen', 4, '09:00', '10:00', ['loc' => 'Besprechungsraum']);
        $changed->setChangeNote('neue Uhrzeit');
        $this->em->flush();
        $this->em->persist(new EventAttendee($changed, $anna));
        // Urlaub
        $vac = new Event($eva, 'vac', 'Urlaub', $mon->modify('+2 days'), $mon->modify('+3 days'), true);
        $vac->setVacationDays(VacationCounter::count($eva, $vac->getStartsAt(), $vac->getEndsAt(), $state));
        $this->em->persist($vac);
        $xmas = new Event($anna, 'vac', 'Urlaub', new \DateTimeImmutable(date('Y').'-12-21'), new \DateTimeImmutable(date('Y').'-12-31'), true);
        $xmas->setVacationDays(VacationCounter::count($anna, $xmas->getStartsAt(), $xmas->getEndsAt(), $state));
        $this->em->persist($xmas);
        $this->em->persist(new Workplace($clara, $mon->modify('+1 day'), 'home'));
        $this->em->flush();
        $this->mail($anna, $ben, $eva);
        $this->contacts($anna, $ben, $eva);
        $this->em->createQuery('DELETE FROM '.\App\Entity\Note::class.' n')->execute();
        foreach ([[$anna, 'Ideen für den Teamtag', "<h2>Vorschläge</h2><ul><li><p>Kletterhalle</p></li><li><p>Kochkurs</p></li></ul><p>Termin im <strong>Juni</strong>, Budget klären.</p>", true], [$anna, 'Anruf Lena Hoffmann', "<p>Angebot bis <strong>Freitag</strong>.</p><p>Rückfrage zu den Lieferzeiten.</p>", false], [$ben, 'Einkauf Büro', "<table><tbody><tr><th><p>Was</p></th><th><p>Menge</p></th></tr><tr><td><p>Druckerpapier</p></td><td><p>5 Pakete</p></td></tr><tr><td><p>Kaffee</p></td><td><p>2 kg</p></td></tr></tbody></table>", true]] as [$who, $t, $b, $all]) {
            $n = new \App\Entity\Note($who);
            $n->change($who, $t, $b);
            $n->release($who);
            $n->setSharedAll($all);
            $this->em->persist($n);
        }
        $this->em->flush();
        $output->writeln('Beispieldaten angelegt. Zugänge: ben, clara, eva mit Passwort „<login>-passwort-123“.');

        return Command::SUCCESS;
    }

    /** Beispielpostfächer (Server „demo“, Inhalt in var/demo-mail) */
    private function mail(Member $anna, Member $ben, Member $eva): void
    {
        foreach ($this->em->getRepository(MailAccount::class)->findAll() as $old) {
            if ($old->isDemo()) {
                $this->demo->reset($old);
                $this->em->remove($old);
            }
        }
        $this->em->flush();
        $acc = function (?Member $owner, string $kind, string $name, string $addr, string $display, int $pos): MailAccount {
            $a = new MailAccount($owner, $kind, $name, $addr, $display);
            $a->setServer('demo', 993, 'ssl', 'demo', 465, 'ssl', $addr);
            $a->setPassword('demo');
            $a->setPosition($pos);
            $this->em->persist($a);

            return $a;
        };
        $buero = $acc($anna, MailAccount::PROTECTED, 'Büro', 'anna@kern-design.example', 'Anna Kern', 0);
        $privat = $acc($anna, MailAccount::PROTECTED, 'Privat', 'anna@example.de', 'Anna Kern', 1);
        $info = $acc(null, MailAccount::SHARED, 'Info', 'info@kern-design.example', 'Kern Design', 0);
        $info->setSetupBy($anna);
        $benBuero = $acc($ben, MailAccount::PROTECTED, 'Büro', 'ben@kern-design.example', 'Ben Roth', 0);
        $benBuero->setSetupBy($anna);
        $this->em->flush();
        foreach ([$anna, $ben, $eva] as $m) {
            $this->em->persist(new SharedAccess($info, $m));
        }
        $n = 0;
        $at = static fn (string $rel) => (new \DateTimeImmutable($rel))->format(DATE_ATOM);
        $put = function (MailAccount $a, string $folder, string $from, string $addr, string $subj, string $html, string $when, array $x = []) use (&$n): array {
            $id = 'demo'.(++$n).'@'.substr((string) strrchr($addr, '@'), 1);
            $m = ['from' => $from, 'fromAddr' => $addr, 'to' => $x['to'] ?? [['name' => $a->getDisplayName(), 'addr' => $a->getAddress()]], 'cc' => [], 'subject' => $subj, 'date' => $when,
                'seen' => $x['seen'] ?? true, 'messageId' => $id, 'inReplyTo' => $x['re'] ?? '', 'references' => isset($x['re']) ? [$x['re']] : [],
                'html' => $html, 'text' => trim(html_entity_decode(strip_tags(str_replace('<br>', "\n", $html)))), 'attachments' => $x['att'] ?? []];
            $this->demo->put($a, $folder, $m);

            return $m;
        };
        $pdf = static fn (string $name) => ['name' => $name, 'mime' => 'application/pdf', 'data' => base64_encode("%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj 2 0 obj<</Type/Pages/Kids[]/Count 0>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF")];
        $tm = $put($buero, 'INBOX', 'Thomas Möller', 't.moeller@moeller-bau.example', 'Abnahme der Webseite am 3. Dezember', 'Hallo Frau Kern,<br><br>wir würden die Abnahme der neuen Webseite gern am <b>Donnerstag, 3. Dezember, um 10:00 Uhr</b> bei uns machen. Passt Ihnen das?<br><br><img src="https://moeller-bau.example/logo.png" width="120"><br>Viele Grüße<br>Thomas Möller', $at('today 09:14'), ['seen' => false]);
        $w1 = $put($buero, 'Sent', 'Anna Kern', 'anna@kern-design.example', 'Weihnachtsfeier im Team?', 'Sollen wir die Weihnachtsfeier dieses Jahr am 18. Dezember machen?', $at('yesterday 17:10'), ['to' => [['name' => 'Team', 'addr' => 'team@kern-design.example']]]);
        $w2 = $put($buero, 'INBOX', 'Clara Weiß', 'clara@kern-design.example', 'Re: Weihnachtsfeier im Team?', 'Ja! Aber bitte erst ab 17 Uhr 😊', $at('yesterday 17:40'), ['re' => $w1['messageId']]);
        $put($buero, 'INBOX', 'Ben Roth', 'ben@kern-design.example', 'Re: Weihnachtsfeier im Team?', 'Klingt gut, ich frag beim Restaurant nach. Ich trag es schon mal in meinen Kalender ein.', $at('today 08:02'), ['seen' => false, 're' => $w2['messageId']]);
        $put($buero, 'INBOX', 'Hosting-Anbieter', 'rechnung@hosting.example', 'Ihre Rechnung Dezember', 'Sehr geehrte Frau Kern,<br><br>anbei Ihre Rechnung für Dezember und die Leistungsübersicht für 2027.<br><br>Mit freundlichen Grüßen<br>Ihr Hosting-Anbieter', $at('-3 days 16:20'), ['seen' => false, 'att' => [$pdf('Rechnung-2026-12.pdf'), $pdf('Leistungsübersicht-2027.pdf')]]);
        $put($buero, 'INBOX', 'Druckerei Lang', 'auftrag@druckerei-lang.example', 'Druckfreigabe bestätigt', 'Ihr Auftrag geht am Freitag in den Druck. Die Lieferung folgt in der Woche darauf.', $at('-4 days 11:05'));
        $put($buero, 'INBOX', 'Paketdienst', 'noreply@paket.example', 'Ihre Sendung wurde zugestellt', 'Ihre Sendung wurde zugestellt.', $at('-5 days 14:12'));
        $put($buero, 'Drafts', 'Anna Kern', 'anna@kern-design.example', 'Angebot Webseite', 'Guten Tag Herr Möller, anbei unser Angebot für die neue Webseite.', $at('yesterday 12:00'), ['to' => [['name' => 'Thomas Möller', 'addr' => 't.moeller@moeller-bau.example']]]);
        $put($buero, 'Sent', 'Anna Kern', 'anna@kern-design.example', 'Druckfreigabe Flyer', 'Guten Tag, die Daten für die Flyer sind freigegeben.', $at('-5 days 10:00'), ['to' => [['name' => 'Druckerei Lang', 'addr' => 'auftrag@druckerei-lang.example']]]);
        $put($buero, 'Archive', 'Steuerbüro Weber', 'kanzlei@steuer-weber.example', 'Jahresabschluss 2025', 'Sehr geehrte Frau Kern, anbei der Jahresabschluss 2025.', $at('-50 days 09:00'));
        $put($buero, 'Junk', 'Gewinnspiel', 'gewinn@spam.example', 'Sie haben gewonnen!', 'Herzlichen Glückwunsch, klicken Sie hier, um Ihren Preis abzuholen.<br><img src="https://spam.example/preis.png">', $at('-4 days 03:00'));
        $put($buero, 'Trash', 'Newsletter', 'news@shop.example', 'Angebote der Woche', 'Diese Woche alles zum halben Preis.', $at('-5 days 06:00'));
        foreach (['Rechnungen', 'Kunden', 'Kunden/Möller Bau', 'Messe 2027'] as $f) {
            $this->demo->createFolder($buero, $f);
        }
        $put($buero, 'Rechnungen', 'Hosting-Anbieter', 'rechnung@hosting.example', 'Rechnung November', 'Sehr geehrte Frau Kern, anbei Ihre Rechnung für November.', $at('-33 days 16:00'), ['att' => [$pdf('Rechnung-2026-11.pdf')]]);
        $put($buero, 'Rechnungen', 'Telefonanbieter', 'rechnung@telefon.example', 'Ihre Rechnung', 'Ihre Rechnung für Oktober steht bereit.', $at('-60 days 08:00'));
        $put($buero, 'Kunden/Möller Bau', 'Thomas Möller', 't.moeller@moeller-bau.example', 'Feedback zum Entwurf', 'Hallo Frau Kern, der Entwurf gefällt uns gut. Zwei kleine Wünsche hätten wir noch.', $at('-40 days 10:00'));
        unset($tm);

        $put($privat, 'INBOX', 'Hausverwaltung', 'service@hausverwaltung.example', 'Ablesung der Heizkosten', 'Guten Tag,<br><br>am 16. Januar werden die Heizkostenzähler abgelesen. Bitte sorgen Sie dafür, dass die Wohnung zugänglich ist.', $at('today 07:30'), ['seen' => false]);
        $put($privat, 'INBOX', 'Bank', 'info@bank.example', 'Kontoauszug November', 'Ihr Kontoauszug steht im Online-Banking bereit.', $at('-3 days 06:00'));
        foreach (['Wohnung', 'Versicherungen'] as $f) {
            $this->demo->createFolder($privat, $f);
        }

        $state = function (MailAccount $a, array $m, string $status, ?Member $by, ?Member $lock = null, bool $live = false): void {
            $s = new MailThreadState($a, \App\Mail\Threads::key($m));
            $s->setStatus($status, $by);
            if ($lock) {
                $s->lock($lock);
                if (!$live) {
                    $ref = new \ReflectionProperty($s, 'heartbeat');
                    $ref->setValue($s, new \DateTimeImmutable('-2 hours'));
                    (new \ReflectionProperty($s, 'draftSince'))->setValue($s, new \DateTimeImmutable('-2 hours'));
                }
            }
            $this->em->persist($s);
        };
        $put($info, 'INBOX', 'Lisa Hoffmann', 'lisa@cafe-hoffmann.example', 'Anfrage Logo und Speisekarte', 'Guten Tag,<br><br>wir eröffnen im Frühjahr ein Café und suchen jemanden für Logo und Speisekarte. Hätten Sie im Januar Zeit für ein erstes Gespräch?<br><br>Viele Grüße<br>Lisa Hoffmann', $at('today 10:05'), ['seen' => false]);
        $pk = $put($info, 'INBOX', 'Peter Klein', 'p.klein@klein-gmbh.example', 'Frage zur Rechnung 2026-118', 'Hallo,<br><br>auf der Rechnung 2026-118 fehlt unsere Bestellnummer. Könnten Sie die Rechnung bitte neu ausstellen?<br><br>Danke und Gruß<br>Peter Klein', $at('today 09:40'));
        $state($info, $pk, 'open', null, $ben, true);
        $sw = $put($info, 'INBOX', 'Stefan Wolf', 'wolf@wolf-steuer.example', 'Visitenkarten falsch gedruckt', 'Guten Tag,<br><br>bei den Visitenkarten ist die Telefonnummer falsch. Wie gehen wir jetzt vor?<br><br>Stefan Wolf', $at('yesterday 15:12'));
        $state($info, $sw, 'open', null, $eva);
        $ms = $put($info, 'INBOX', 'Möbelhaus Sommer', 'marketing@sommer-moebel.example', 'Termin für das Fotoshooting', 'Hallo zusammen,<br><br>passt Ihnen nächste Woche ein Termin für das Fotoshooting in unserer Ausstellung?', $at('yesterday 14:02'));
        $reply = $put($info, 'Sent', 'Ben Roth · Kern Design', 'info@kern-design.example', 'Re: Termin für das Fotoshooting', 'Hallo,<br><br>gern, dann am Dienstag um 10 Uhr bei Ihnen. Wir bringen alles mit.<br><br>Viele Grüße<br>Ben Roth', $at('yesterday 16:40'), ['re' => $ms['messageId'], 'to' => [['name' => 'Möbelhaus Sommer', 'addr' => 'marketing@sommer-moebel.example']]]);
        $this->em->persist(new \App\Entity\MailSentBy($info, $reply['messageId'], $ben));
        $state($info, $ms, 'answered', $ben);
        $kv = $put($info, 'Archive', 'Kathrin Vogel', 'k.vogel@example.de', 'Danke für die schnelle Hilfe', 'Hallo, vielen Dank, die Dateien sind angekommen.', $at('-3 days 09:00'));
        $state($info, $kv, 'done', $eva);

        $put($benBuero, 'INBOX', 'Thomas Möller', 't.moeller@moeller-bau.example', 'Fotos für die Referenzseite', 'Hallo Herr Roth,<br><br>anbei kommen die Fotos nächste Woche.', $at('today 08:30'), ['seen' => false]);
        $this->em->flush();
    }

    private function contacts(Member $anna, Member $ben, Member $eva): void
    {
        $this->em->createQuery('DELETE FROM '.\App\Entity\Contact::class.' c')->execute();
        $mk = function (?Member $owner, string $addr, string $name, array $f = [], ?Member $by = null): \App\Entity\Contact {
            $c = new \App\Entity\Contact($owner, $addr, $name);
            foreach ($f as $k => $v) {
                $c->set($k, $v, $by);
            }
            $this->em->persist($c);

            return $c;
        };
        $moeller = $mk(null, 't.moeller@moeller-bau.example', 'Thomas Möller', ['phone' => '0211 4711 23', 'birthday' => (new \DateTimeImmutable('+3 days'))->format('d.m.'), 'note' => 'Ansprechpartner für die neue Webseite'], $ben);
        $moeller->setBirthdayFor($anna, true);
        $mk(null, 'auftrag@druckerei-lang.example', 'Druckerei Lang', ['phone' => '0211 33 44 55', 'note' => 'Lieferzeit meist 5 Werktage'], $eva);
        $mk($anna, 't.moeller@moeller-bau.example', 'Thomas Möller', ['phone' => '0172 555 0101'], $anna);
        $mk($anna, 'ben@kern-design.example', 'Ben Roth', ['birthday' => (new \DateTimeImmutable('+1 day'))->format('d.m.').'1992'], $anna);
        $mk($anna, 'clara@kern-design.example', 'Clara Weiß', ['birthday' => '03.12.1995'], $anna);
        $auto = $mk($anna, 'rechnung@hosting.example', 'Hosting-Anbieter');
        $auto->setAuto(true);
        $mk(null, 'lisa@cafe-hoffmann.example', 'Lisa Hoffmann')->setSource('Info');
        $this->em->flush();
    }
}
