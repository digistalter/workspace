<?php

declare(strict_types=1);

namespace App\Mail;

use App\Entity\MailAccount;
use App\Entity\MailOutbox;
use App\Entity\MailSentBy;
use App\Entity\Member;
use App\Entity\SharedAccess;
use App\Security\Crypto;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/** Konten einer Person, sichere Anzeige von Mails, Versand mit Postausgang. */
final class MailService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ImapGateway $imap,
        private readonly DemoGateway $demo,
        private readonly \App\Security\NetGuard $guard,
        #[Autowire('%kernel.environment%')] private readonly string $env,
        #[Autowire('%kernel.project_dir%/var/uploads')] private readonly string $uploads,
    ) {}

    public function gateway(MailAccount $a): MailGateway
    {
        return $a->isDemo() && 'prod' !== $this->env ? $this->demo : $this->imap;
    }

    /** @return list<MailAccount> Eigene (auch vom Admin eingerichtete) und gemeinsame Postfächer mit Zugriff */
    public function accounts(Member $m): array
    {
        $own = $this->em->getRepository(MailAccount::class)->findBy(['owner' => $m], ['position' => 'ASC', 'id' => 'ASC']);
        $shared = array_map(static fn (SharedAccess $s) => $s->getAccount(), $this->em->getRepository(SharedAccess::class)->findBy(['member' => $m]));
        usort($shared, static fn ($a, $b) => $a->getId() <=> $b->getId());

        return [...$own, ...$shared];
    }

    /** Server eines Kontos prüfen (keine internen Adressen); liefert eine Meldung oder null */
    public function checkServers(MailAccount $a): ?string
    {
        try {
            $this->guard->checkMailHost($a->getImapHost());
            $this->guard->checkMailHost($a->getSmtpHost());
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }

        return null;
    }

    public function canUse(Member $m, MailAccount $a): bool
    {
        if ($a->getOwner() === $m) {
            return true;
        }

        return $a->isShared() && null !== $this->em->getRepository(SharedAccess::class)->findOneBy(['account' => $a, 'member' => $m]);
    }

    /** @return list<Member> */
    public function team(MailAccount $a): array
    {
        return array_map(static fn (SharedAccess $s) => $s->getMember(), $this->em->getRepository(SharedAccess::class)->findBy(['account' => $a]));
    }

    /**
     * HTML einer Mail bereinigen: keine Skripte, keine Formulare; externe Bilder blockiert, bis man sie lädt.
     *
     * $structure: Klassen und IDs behalten, damit sich der zitierte Verlauf erkennen lässt (nur für die Anzeige).
     *
     * @return array{html: string, blocked: int}
     */
    public function sanitize(string $html, bool $images, string $cidBase, bool $structure = false): array
    {
        $cfg = (new HtmlSanitizerConfig())->allowSafeElements()->allowStaticElements()
            ->allowLinkSchemes(['http', 'https', 'mailto'])->allowMediaSchemes(['http', 'https', 'data', 'cid'])
            ->allowAttribute('style', '*')->allowAttribute('align', '*')->allowAttribute('width', '*')->allowAttribute('height', '*')->allowAttribute('bgcolor', '*')
            ->forceAttribute('a', 'target', '_blank')->forceAttribute('a', 'rel', 'noopener noreferrer')
            ->withMaxInputLength(2_000_000);
        if ($structure) {
            $cfg = $cfg->allowAttribute('class', '*')->allowAttribute('id', '*')->allowAttribute('data-smartmail', '*');
        }
        $clean = (new HtmlSanitizer($cfg))->sanitize($html);
        $blocked = 0;
        // Bilder: eingebettete (cid:) zeigen, externe nur nach Freigabe
        $clean = (string) preg_replace_callback('/<img\b([^>]*?)\bsrc\s*=\s*"([^"]*)"([^>]*)>/i', function ($m) use ($images, $cidBase, &$blocked) {
            $src = html_entity_decode($m[2]);
            if (str_starts_with(strtolower($src), 'cid:')) {
                return '<img'.$m[1].'src="'.htmlspecialchars($cidBase.rawurlencode(substr($src, 4))).'"'.$m[3].'>';
            }
            if (str_starts_with(strtolower($src), 'data:') || $images) {
                return $m[0];
            }
            ++$blocked;

            return '<img'.$m[1].'alt=""'.$m[3].' data-blocked="1">';
        }, $clean);
        // Hintergrundbilder in style-Angaben ebenfalls blockieren
        if (!$images) {
            $clean = (string) preg_replace_callback('/url\(([^)]*)\)/i', function ($m) use (&$blocked) {
                ++$blocked;

                return 'none';
            }, $clean);
        }

        return ['html' => $clean, 'blocked' => $blocked];
    }

    /**
     * Mail senden. Bei Fehlern landet sie im Postausgang; der Cronjob versucht es weiter.
     *
     * @param array{to: list<string>, cc: list<string>, bcc: list<string>, subject: string, html: string, inReplyTo?: string, references?: list<string>, attachments?: list<string>, extra?: list<array{name: string, mime: string, data: string}>} $d
     *
     * @return array{sent: bool, messageId: string, error?: string}
     */
    public function send(MailAccount $a, Member $by, array $d): array
    {
        $email = (new Email())
            ->from(new Address($a->getAddress(), $a->isShared() ? $by->getName().' · '.$a->getDisplayName() : $a->getDisplayName()))
            ->subject($d['subject'])
            ->html($d['html'])
            ->text(self::text($d['html']));
        foreach (['to', 'cc', 'bcc'] as $k) {
            foreach ($d[$k] as $addr) {
                $email->{'add'.ucfirst($k)}(Address::create($addr));
            }
        }
        $msgId = bin2hex(random_bytes(12)).'@'.substr((string) strrchr($a->getAddress(), '@'), 1);
        $email->getHeaders()->addIdHeader('Message-ID', $msgId);
        if (!empty($d['inReplyTo'])) {
            $email->getHeaders()->addIdHeader('In-Reply-To', $d['inReplyTo']);
            $email->getHeaders()->addIdHeader('References', array_values(array_filter([...($d['references'] ?? []), $d['inReplyTo']])));
        }
        foreach ($d['attachments'] ?? [] as $id) {
            $f = $this->upload($by, $id);
            if (null !== $f) {
                $email->attachFromPath($f['path'], $f['name'], $f['mime']);
            }
        }
        foreach ($d['extra'] ?? [] as $x) {
            $email->attach($x['data'], $x['name'], $x['mime'] ?: 'application/octet-stream');
        }
        if ($a->isShared()) {
            $this->em->persist(new MailSentBy($a, $msgId, $by));
            $this->em->flush();
        }
        try {
            $this->deliver($a, $email);
        } catch (\Throwable $e) {
            $this->em->persist(new MailOutbox($a, Crypto::encrypt($email->toString()), $by));
            $this->em->flush();

            return ['sent' => false, 'messageId' => $msgId, 'error' => 'Die Mail liegt im Postausgang und wird gleich erneut gesendet.'];
        }

        return ['sent' => true, 'messageId' => $msgId];
    }

    public function deliver(MailAccount $a, Email $email): void
    {
        if ($a->isDemo() && 'prod' !== $this->env) {
            $this->demo->deliver($a, $email);

            return;
        }
        $this->guard->checkMailHost($a->getSmtpHost());
        $scheme = 'ssl' === $a->getSmtpSecurity() ? 'smtps' : 'smtp';
        $dsn = \sprintf('%s://%s:%s@%s:%d', $scheme, rawurlencode($a->getLogin()), rawurlencode($a->getPassword()), $a->getSmtpHost(), $a->getSmtpPort());
        if ('none' === $a->getSmtpSecurity()) {
            $dsn .= '?auto_tls=false';
        }
        (new Mailer(Transport::fromDsn($dsn)))->send($email);
        // Gesendete Mail im Postfach ablegen (Gmail macht das selbst). Klappt das nicht, ist sie trotzdem verschickt
        // und darf nicht im Postausgang landen, sonst ginge sie ein zweites Mal raus.
        if (!str_contains($a->getSmtpHost(), 'gmail.com')) {
            try {
                $sent = $this->special($a, 'se');
                if (null !== $sent) {
                    $this->imap->append($a, $sent, $email->toString(), true);
                }
            } catch (\Throwable) {
            }
        }
    }

    /** Postausgang erneut versuchen (vom Cronjob) */
    public function retryOutbox(): int
    {
        $n = 0;
        foreach ($this->em->getRepository(MailOutbox::class)->findBy([], ['id' => 'ASC'], 20) as $o) {
            try {
                $raw = Crypto::decrypt($o->getPayload());
                $this->deliverRaw($o->getAccount(), $raw);
                $this->em->remove($o);
                ++$n;
            } catch (\Throwable $e) {
                $o->failed($e->getMessage());
            }
        }
        $this->em->flush();

        return $n;
    }

    private function deliverRaw(MailAccount $a, string $raw): void
    {
        $this->guard->checkMailHost($a->getSmtpHost());
        $scheme = 'ssl' === $a->getSmtpSecurity() ? 'smtps' : 'smtp';
        $dsn = \sprintf('%s://%s:%s@%s:%d', $scheme, rawurlencode($a->getLogin()), rawurlencode($a->getPassword()), $a->getSmtpHost(), $a->getSmtpPort());
        $transport = Transport::fromDsn($dsn);
        $msg = new \Symfony\Component\Mime\RawMessage($raw);
        // Kopfzeilen entfalten: lange To-Zeilen gehen über mehrere Zeilen
        $head = (string) preg_replace("/\r?\n[ \t]+/", ' ', (string) strstr($raw, "\r\n\r\n", true));
        preg_match_all('/^(?:To|Cc|Bcc):\s*(.*)$/mi', $head, $mm);
        $rcpt = [];
        foreach ($mm[1] as $line) {
            foreach (explode(',', $line) as $p) {
                if (preg_match('/<([^>]+)>/', $p, $x) || preg_match('/(\S+@\S+)/', $p, $x)) {
                    $rcpt[] = new Address(trim($x[1]));
                }
            }
        }
        $transport->send($msg, new \Symfony\Component\Mailer\Envelope(new Address($a->getAddress()), $rcpt));
    }

    /**
     * Entwurf als Mail in den Ordner „Entwürfe“ legen.
     *
     * @param array{to: list<string>, cc: list<string>, subject: string, html: string} $d
     */
    public function appendDraft(MailAccount $a, string $folder, array $d): string
    {
        $email = (new Email())->from(new Address($a->getAddress(), $a->getDisplayName()))->subject($d['subject'])->html($d['html'] ?: ' ')->text(self::text($d['html']));
        foreach ($d['to'] as $x) {
            try { $email->addTo(Address::create($x)); } catch (\Throwable) {}
        }
        foreach ($d['cc'] as $x) {
            try { $email->addCc(Address::create($x)); } catch (\Throwable) {}
        }
        $msgId = bin2hex(random_bytes(12)).'@'.substr((string) strrchr($a->getAddress(), '@'), 1);
        $email->getHeaders()->addIdHeader('Message-ID', $msgId);
        $this->gateway($a)->append($a, $folder, $email->toString(), true);

        return $msgId;
    }

    /** Pfad des Ordners mit einer besonderen Rolle (in, dr, se, ar, sp, tr). */
    public function special(MailAccount $a, string $role): ?string
    {
        foreach ($this->gateway($a)->folders($a) as $f) {
            if ($f['special'] === $role) {
                return $f['path'];
            }
        }

        return null;
    }

    // ---- Anhänge beim Schreiben ----

    /** @return array{id: string, name: string, size: int} */
    public function storeUpload(Member $m, string $tmpPath, string $name, string $mime): array
    {
        $dir = $this->uploads.'/'.$m->getId();
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $id = bin2hex(random_bytes(12));
        $size = (int) filesize($tmpPath);
        file_put_contents($dir.'/'.$id, Crypto::encrypt((string) file_get_contents($tmpPath)));
        file_put_contents($dir.'/'.$id.'.json', json_encode(['name' => $name, 'mime' => $mime, 'size' => $size]));

        return ['id' => $id, 'name' => $name, 'size' => $size];
    }

    /** @return array{path: string, name: string, mime: string}|null */
    private function upload(Member $m, string $id): ?array
    {
        if (!preg_match('/^[a-f0-9]{24}$/', $id)) {
            return null;
        }
        $f = $this->uploads.'/'.$m->getId().'/'.$id;
        if (!is_file($f)) {
            return null;
        }
        $meta = json_decode((string) file_get_contents($f.'.json'), true);
        $tmp = tempnam(sys_get_temp_dir(), 'ws');
        file_put_contents($tmp, Crypto::decrypt((string) file_get_contents($f)));

        return ['path' => $tmp, 'name' => (string) $meta['name'], 'mime' => (string) $meta['mime']];
    }

    public static function text(string $html): string
    {
        $t = (string) preg_replace(['/<br\s*\/?>/i', '/<\/p>/i', '/<\/div>/i'], "\n", $html);

        return trim(html_entity_decode(strip_tags($t)));
    }
}
