<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Member;
use App\Entity\WorkspaceSettings;
use App\Install\InstallState;
use App\Security\Crypto;
use App\Service\Qr;
use App\Service\Codes;
use Doctrine\ORM\EntityManagerInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\TotpAuthenticatorInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Einmalige Installation über install.php: 9 Schritte, danach dauerhaft gesperrt.
 * Der Fortschritt steht in der Sitzung; jeder Schritt prüft, ob die vorigen erledigt sind.
 */
final class InstallController extends AbstractController
{
    private const TOTAL = 9;

    public function __construct(
        private readonly InstallState $state,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly TotpAuthenticatorInterface $totp,
    ) {}

    #[Route('/install', name: 'install', methods: ['GET', 'POST'])]
    public function step(Request $req, EntityManagerInterface $em): Response
    {
        if ($this->state->isInstalled()) {
            return $this->render('install/done.html.twig', [], new Response('', 404));
        }
        $s = $req->getSession();
        $step = max(1, min((int) $s->get('install_step', 1), self::TOTAL));
        if ($req->isMethod('POST') && $req->request->has('back') && $step > 1 && $step <= 6) {
            $s->set('install_step', $step - 1);

            return $this->redirectToRoute('install');
        }
        $error = null;
        $view = ['step' => $step, 'total' => self::TOTAL];

        switch ($step) {
            case 1:
                $code = $this->installCode();
                if ($req->isMethod('POST')) {
                    if (hash_equals($code, strtoupper(trim((string) $req->request->get('code'))))) {
                        return $this->next($s, 2);
                    }
                    $error = 'Der Code stimmt nicht. Er steht in der Datei „installationscode.txt“.';
                }
                break;

            case 2:
                $checks = $this->checks($req);
                $view['checks'] = $checks;
                $view['allOk'] = !\in_array(false, array_column($checks, 'ok'), true);
                if ($req->isMethod('POST') && $view['allOk']) {
                    return $this->next($s, 3);
                }
                break;

            case 3:
                $view['db'] = $s->get('install_db', ['host' => 'localhost', 'port' => '3306', 'name' => '', 'user' => '']);
                if ($req->isMethod('POST')) {
                    $db = ['host' => trim((string) $req->request->get('host')), 'port' => trim((string) $req->request->get('port', '3306')), 'name' => trim((string) $req->request->get('name')), 'user' => trim((string) $req->request->get('user')), 'pass' => (string) $req->request->get('pass')];
                    $view['db'] = $db;
                    $error = $this->connectDatabase($db);
                    if (null === $error) {
                        unset($db['pass']);
                        $s->set('install_db', $db);

                        return $this->next($s, 4);
                    }
                }
                break;

            case 4:
                $ws = $em->find(WorkspaceSettings::class, 1);
                $view['mode'] = $s->get('install_mode');
                if ($req->isMethod('POST')) {
                    $mode = (string) $req->request->get('mode');
                    if (\in_array($mode, [WorkspaceSettings::MODE_SINGLE, WorkspaceSettings::MODE_TEAM], true)) {
                        $ws ??= new WorkspaceSettings();
                        $ws->chooseMode($mode);
                        $em->persist($ws);
                        $em->flush();
                        $s->set('install_mode', $mode);

                        return $this->next($s, 5);
                    }
                }
                break;

            case 5:
                $view['states'] = WorkspaceSettings::STATES;
                if ($req->isMethod('POST')) {
                    $state = (string) $req->request->get('state');
                    $ws = $em->find(WorkspaceSettings::class, 1) ?? new WorkspaceSettings();
                    $ws->setHolidayState(\in_array($state, WorkspaceSettings::STATES, true) ? $state : '');
                    $em->persist($ws);
                    $em->flush();

                    return $this->next($s, 6);
                }
                break;

            case 6:
                $view['single'] = (bool) $em->find(WorkspaceSettings::class, 1)?->isSingle();
                if ($req->isMethod('POST')) {
                    $name = trim((string) $req->request->get('name'));
                    $login = mb_strtolower(trim((string) $req->request->get('login')));
                    $pw = (string) $req->request->get('password');
                    $error = match (true) {
                        '' === $name => 'Bitte gib deinen Namen ein.',
                        !preg_match('/^[a-z0-9._-]{2,40}$/', $login) => 'Der Benutzername darf nur Kleinbuchstaben, Ziffern, Punkt, Minus und Unterstrich enthalten.',
                        mb_strlen($pw) < 12 => 'Das Passwort braucht mindestens 12 Zeichen.',
                        $pw !== (string) $req->request->get('password2') => 'Die Passwörter stimmen nicht überein.',
                        default => null,
                    };
                    if (null === $error) {
                        $m = $em->getRepository(Member::class)->findOneBy([]) ?? new Member($name, $login, Member::COLORS[0], Member::ROLE_ADMIN);
                        $m->setName($name);
                        $m->setPassword($this->hasher->hashPassword($m, $pw));
                        $em->persist($m);
                        $em->flush();
                        $s->set('install_member', $m->getId());

                        return $this->next($s, 7);
                    }
                }
                break;

            case 7:
                $m = $this->member($s, $em);
                if (!$s->has('install_totp')) {
                    $s->set('install_totp', $this->totp->generateSecret());
                }
                $m->setTotpSecret((string) $s->get('install_totp'));
                $em->flush();
                if ($req->isMethod('POST')) {
                    if ($this->totp->checkCode($m, preg_replace('/\D/', '', (string) $req->request->get('code')) ?? '')) {
                        return $this->next($s, 8);
                    }
                    $error = 'Der Code stimmt nicht. Prüfe, ob die Uhrzeit auf dem Handy stimmt.';
                }
                $view['qr'] = Qr::svg($this->totp->getQRContent($m));
                $view['secret'] = trim(chunk_split((string) $s->get('install_totp'), 4, ' '));
                break;

            case 8:
                $m = $this->member($s, $em);
                if (!$s->has('install_codes')) {
                    $codes = Codes::backupCodes();
                    $m->setBackupCodes($codes);
                    $em->flush();
                    $s->set('install_codes', $codes);
                }
                if ($req->isMethod('POST') && $req->request->get('saved')) {
                    $s->remove('install_codes');

                    return $this->next($s, 9);
                }
                $view['codes'] = $s->get('install_codes');
                break;

            case 9:
                $ws = $em->find(WorkspaceSettings::class, 1);
                $view['cronUrl'] = $req->getSchemeAndHttpHost().'/cron/'.$this->state->cronSecret();
                $view['cronOk'] = null !== $ws?->getLastCronRun();
                if ($req->isMethod('POST') && $view['cronOk']) {
                    $this->state->markInstalled();
                    $s->invalidate();

                    return $this->redirectToRoute('app_login');
                }
                break;
        }

        return $this->render('install/step.html.twig', $view + ['error' => $error]);
    }

    /** Fragt ab, ob der Cronjob schon einmal gelaufen ist (Schritt 8 prüft das von selbst). */
    #[Route('/install/cron-status', name: 'install_cron_status')]
    public function cronStatus(EntityManagerInterface $em): JsonResponse
    {
        if ($this->state->isInstalled()) {
            return new JsonResponse(['ok' => true]);
        }

        return new JsonResponse(['ok' => null !== $em->find(WorkspaceSettings::class, 1)?->getLastCronRun()]);
    }

    private function next(SessionInterface $s, int $step): Response
    {
        $s->set('install_step', $step);

        return $this->redirectToRoute('install');
    }

    private function member(SessionInterface $s, EntityManagerInterface $em): Member
    {
        $m = $em->find(Member::class, (int) $s->get('install_member'));
        if (!$m instanceof Member) {
            $s->set('install_step', 6);
            throw $this->createNotFoundException();
        }

        return $m;
    }

    /** Code in einer Datei außerhalb von public/, lesbar nur per FTP. */
    private function installCode(): string
    {
        $f = $this->state->codeFile();
        if (!is_file($f)) {
            file_put_contents($f, Codes::installCode()."\n");
        }

        return strtoupper(trim((string) file_get_contents($f)));
    }

    /** @return list<array{label: string, bad: string, ok: bool, hint: string}> */
    private function checks(Request $req): array
    {
        $ext = ['sodium', 'intl', 'mbstring', 'pdo_mysql', 'openssl', 'ctype', 'iconv'];
        $missing = array_values(array_filter($ext, static fn ($e) => !\extension_loaded($e)));
        $docRoot = realpath((string) $req->server->get('DOCUMENT_ROOT'));
        $publicDir = realpath($this->state->projectDir().'/public');
        $mail = false;
        foreach ([['imap.gmail.com', 993], ['imap.gmx.net', 993]] as [$h, $p]) {
            $c = @fsockopen('ssl://'.$h, $p, $errno, $errstr, 4);
            if ($c) {
                fclose($c);
                $mail = true;
                break;
            }
        }
        $writable = is_writable($this->state->projectDir().'/var') && is_writable($this->state->projectDir());

        return [
            ['label' => 'PHP 8.4 mit allen nötigen Erweiterungen', 'bad' => 'PHP 8.4 oder eine nötige Erweiterung fehlt', 'ok' => \PHP_VERSION_ID >= 80400 && [] === $missing, 'hint' => [] === $missing ? 'Stell im Kundenmenü deines Anbieters PHP 8.4 oder neuer ein.' : 'Es fehlen: '.implode(', ', $missing).'. Aktiviere sie im Kundenmenü deines Anbieters.'],
            ['label' => 'Sichere Verbindung (HTTPS)', 'bad' => 'Keine sichere Verbindung (HTTPS)', 'ok' => $req->isSecure() || 'dev' === $this->getParameter('kernel.environment'), 'hint' => 'Aktiviere im Kundenmenü ein Zertifikat für die Domain (zum Beispiel Let’s Encrypt) und rufe die Seite mit https:// auf.'],
            ['label' => 'Der Workspace kann seine Daten speichern', 'bad' => 'Der Workspace kann seine Daten nicht speichern', 'ok' => $writable, 'hint' => 'Der Workspace braucht Schreibrechte für seinen Ordner und den Unterordner „var“.'],
            ['label' => 'Die Domain zeigt auf den Ordner „public“', 'bad' => 'Die Domain zeigt noch nicht auf den Ordner „public“', 'ok' => false !== $docRoot && $docRoot === $publicDir, 'hint' => 'Stell im Kundenmenü deines Anbieters bei der Domain den Ordner „public“ ein und lade diese Seite neu.'],
            ['label' => 'Verbindung zu fremden Mailservern möglich', 'bad' => 'Keine Verbindung zu fremden Mailservern', 'ok' => $mail, 'hint' => 'Dein Anbieter erlaubt keine Verbindungen zu anderen Mailservern. Ohne sie kann der Workspace keine Postfächer abrufen; frag beim Anbieter nach oder nutze einen eigenen Server.'],
        ];
    }

    /**
     * Prüft die Zugangsdaten, schreibt die Konfiguration und legt die Tabellen an. Gibt bei Erfolg null zurück.
     *
     * @param array{host: string, port: string, name: string, user: string, pass: string} $db
     */
    private function connectDatabase(array $db): ?string
    {
        if ('' === $db['name'] || '' === $db['user']) {
            return 'Bitte gib Datenbank und Benutzer an.';
        }
        try {
            // Server als Pfad (/run/…/mysqld.sock) = Verbindung über Socket, sonst über Netzwerk
            $socket = str_starts_with($db['host'], '/');
            $dsn = $socket ? \sprintf('mysql:unix_socket=%s;dbname=%s;charset=utf8mb4', $db['host'], $db['name']) : \sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $db['host'], (int) $db['port'], $db['name']);
            $pdo = new \PDO($dsn, $db['user'], $db['pass'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_TIMEOUT => 5]);
            $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
        } catch (\PDOException) {
            return 'Keine Verbindung. Prüfe Server, Datenbank, Benutzer und Passwort.';
        }
        $isMaria = str_contains(strtolower($version), 'mariadb');
        $num = preg_match('/^(\d+\.\d+)/', $version, $mm) ? (float) $mm[1] : 0.0;
        if (($isMaria && $num < 10.11) || (!$isMaria && $num < 8.0)) {
            return 'Die Datenbank ist zu alt. Nötig sind MySQL ab 8.0 oder MariaDB ab 10.11.';
        }
        $serverVersion = $isMaria ? preg_replace('/^([\d.]+).*$/', '$1', $version).'-MariaDB' : preg_replace('/^([\d.]+).*$/', '$1', $version);
        $url = $socket
            ? \sprintf('mysql://%s:%s@localhost/%s?unix_socket=%s&serverVersion=%s&charset=utf8mb4', rawurlencode($db['user']), rawurlencode($db['pass']), rawurlencode($db['name']), rawurlencode($db['host']), $serverVersion)
            : \sprintf('mysql://%s:%s@%s:%d/%s?serverVersion=%s&charset=utf8mb4', rawurlencode($db['user']), rawurlencode($db['pass']), $db['host'], (int) $db['port'], rawurlencode($db['name']), $serverVersion);

        // „%“ verdoppeln, sonst hält Symfony es für einen Platzhalter (resolve:)
        $url = str_replace('%', '%%', $url);

        // Konfiguration außerhalb von public/ schreiben
        $appEnv = 'prod' === $this->getParameter('kernel.environment') ? "APP_ENV=prod\nAPP_DEBUG=0\n" : '';
        $env = $appEnv."APP_SECRET=".bin2hex(random_bytes(16))."\nDATABASE_URL=\"".$url."\"\n";
        if (false === @file_put_contents($this->state->envFile(), $env)) {
            return 'Die Konfiguration lässt sich nicht speichern. Prüfe die Schreibrechte.';
        }
        @chmod($this->state->envFile(), 0600);
        Crypto::createKey();

        // Tabellen anlegen: eigener Kernel mit der neuen Datenbank
        $_SERVER['DATABASE_URL'] = $_ENV['DATABASE_URL'] = $url;
        $kernel = new \App\Kernel((string) $this->getParameter('kernel.environment'), false);
        $app = new Application($kernel);
        $app->setAutoExit(false);
        $out = new BufferedOutput();
        $code = $app->run(new ArrayInput(['command' => 'doctrine:migrations:migrate', '--no-interaction' => true, '--allow-no-migration' => true]), $out);
        $kernel->shutdown();

        return 0 === $code ? null : 'Die Tabellen ließen sich nicht anlegen.';
    }
}
