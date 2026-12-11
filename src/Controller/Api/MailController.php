<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\MailAccount;
use App\Entity\MailSentBy;
use App\Entity\MailThreadState;
use App\Entity\Member;
use App\Entity\TrustedSender;
use App\Mail\MailHistory;
use App\Mail\MailService;
use App\Mail\Providers;
use App\Mail\Threads;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;

/** E-Mail: Konten, Ordner, Unterhaltungen, Aktionen, Schreiben; gemeinsame Postfächer mit Sperre und Stand. */
#[Route('/api/mail')]
final class MailController extends ApiBase
{
    private const PER_PAGE = 50;

    public function __construct(private readonly EntityManagerInterface $em, private readonly MailService $mail, private readonly \App\Contacts\ContactService $contacts, private readonly \App\Mail\MailRules $rules) {}

    // ---------- Konten ----------

    #[Route('/accounts', methods: ['GET'])]
    public function accounts(): JsonResponse
    {
        return new JsonResponse(array_map(fn (MailAccount $a) => $this->accountJson($a), $this->mail->accounts($this->me())));
    }

    /** @return array<string, mixed> */
    private function accountJson(MailAccount $a): array
    {
        return [
            'id' => $a->getId(), 'name' => $a->getName(), 'address' => $a->getAddress(), 'displayName' => $a->getDisplayName(),
            'shared' => $a->isShared(), 'avatar' => $a->isShared() ? $a->getAvatar() : null, 'unread' => $a->getUnread(), 'error' => $a->getError(),
            // Ordner und Regeln: eigene Postfächer jede Person, gemeinsame nur der Admin
            'manage' => $this->rules->mayManage($this->me(), $a),
            // Postfächer und Signaturen richtet der Admin ein; die Signatur gilt für alle Postfächer der Person
            'signature' => $this->me()->getSignature(),
            'team' => $a->isShared() ? array_map(static fn (Member $m) => ['id' => $m->getId(), 'name' => $m->getName(), 'color' => $m->getColor(), 'avatar' => $m->getAvatar()], $this->mail->team($a)) : [],
        ];
    }

    #[Route('/detect', methods: ['GET'])]
    public function detect(Request $r): JsonResponse
    {
        // Unbekannter Anbieter: null (JsonResponse würde aus null sonst {} machen)
        return new JsonResponse(json_encode(Providers::detect((string) $r->query->get('address'))), json: true);
    }

    // ---------- Ordner ----------

    #[Route('/{id}/folders', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function folders(int $id): JsonResponse
    {
        $a = $this->account($id);
        try {
            $f = $this->mail->gateway($a)->folders($a);
            $a->ok();
            foreach ($f as $x) {
                if ('in' === $x['special']) {
                    $a->setUnread($x['unread']);
                }
            }
            $this->em->flush();
        } catch (\Throwable) {
            $a->fail('Anmeldung beim Anbieter fehlgeschlagen.');
            $this->em->flush();

            return $this->fail('Anmeldung bei '.substr((string) strrchr($a->getAddress(), '@'), 1).' fehlgeschlagen.', 502);
        }

        return new JsonResponse($f);
    }

    #[Route('/{id}/folders', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function folderAction(int $id, Request $r): JsonResponse
    {
        $a = $this->account($id);
        if (!$this->rules->mayManage($this->me(), $a)) {
            return $this->fail('Ordner im gemeinsamen Postfach legt der Admin an.', 403);
        }
        $b = $this->body($r);
        $g = $this->mail->gateway($a);
        $path = (string) ($b['path'] ?? '');
        match ((string) ($b['action'] ?? '')) {
            'create' => $g->createFolder($a, $path),
            'rename' => $g->renameFolder($a, $path, (string) ($b['newPath'] ?? '')),
            'delete' => $this->deleteFolder($a, $path),
            default => null,
        };
        // Regeln folgen dem Ordner
        if ('rename' === ($b['action'] ?? '')) {
            $this->rules->folderRenamed($a, $path, (string) ($b['newPath'] ?? ''));
        } elseif ('delete' === ($b['action'] ?? '')) {
            $this->rules->folderDeleted($a, $path);
        }
        $this->em->flush();

        return new JsonResponse($g->folders($a));
    }

    private function deleteFolder(MailAccount $a, string $path): void
    {
        // Mails darin wandern vorher in den Papierkorb
        $g = $this->mail->gateway($a);
        $trash = $this->mail->special($a, 'tr');
        foreach ($g->folders($a) as $f) {
            if (($f['path'] === $path || str_starts_with($f['path'], $path.'/') || str_starts_with($f['path'], $path.'.')) && null !== $trash) {
                $uids = array_column($g->list($a, $f['path'], 1, 10000, 'all', '')['items'], 'uid');
                if ($uids) {
                    $g->move($a, $f['path'], $uids, $trash);
                }
            }
        }
        $g->deleteFolder($a, $path);
    }

    // ---------- Liste und Unterhaltung ----------

    #[Route('/{id}/list', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function list(int $id, Request $r): JsonResponse
    {
        $a = $this->account($id);
        $folder = (string) $r->query->get('folder', 'INBOX');
        $filter = (string) $r->query->get('filter', 'all');
        try {
            // Beim Öffnen des Posteingangs gleich einsortieren, nicht erst beim nächsten Abruf
            if ('INBOX' === $folder && 1 === $r->query->getInt('page', 1)) {
                $this->rules->run($a);
            }
            $res = $this->mail->gateway($a)->list($a, $folder, max(1, $r->query->getInt('page', 1)), self::PER_PAGE, 'open' === $filter ? 'all' : $filter, trim((string) $r->query->get('q', '')));
        } catch (\Throwable) {
            return $this->fail('Die Mails ließen sich nicht laden.', 502);
        }
        $threads = Threads::group($res['items']);
        if ($a->isShared()) {
            $states = [];
            foreach ($this->em->getRepository(MailThreadState::class)->findBy(['account' => $a, 'threadKey' => array_column($threads, 'thread')]) as $s) {
                $states[$s->getThreadKey()] = $s;
            }
            foreach ($threads as &$t) {
                $t['state'] = $this->stateJson($states[$t['thread']] ?? null);
            }
            unset($t);
            if ('open' === $filter) {
                $threads = array_values(array_filter($threads, static fn ($t) => \in_array($t['state']['status'], ['open', 'work'], true)));
            }
        }

        return new JsonResponse(['threads' => $threads, 'total' => $res['total'], 'perPage' => self::PER_PAGE]);
    }

    /** @return array<string, mixed> */
    private function stateJson(?MailThreadState $s): array
    {
        if (null === $s) {
            return ['status' => 'open', 'by' => null, 'live' => null, 'draft' => null];
        }
        $lock = $s->getLockedBy();

        return [
            'status' => $s->isLive() && 'open' === $s->getStatus() ? 'work' : ($lock && 'open' === $s->getStatus() ? 'work' : $s->getStatus()),
            'by' => $s->getPerson()?->getId() ?? $lock?->getId(),
            'live' => $s->isLive() ? $lock?->getId() : null,
            'draft' => !$s->isLive() && $lock ? ['by' => $lock->getId(), 'since' => $s->getDraftSince()?->format(DATE_ATOM)] : null,
            'at' => $s->getUpdatedAt()->format(DATE_ATOM),
            'takenFrom' => $s->getTakenFrom()?->getId(), 'lockedBy' => $lock?->getId(),
        ];
    }

    /** Suche im ganzen Konto (ohne Spam und Papierkorb), höchstens 5 Unterhaltungen */
    #[Route('/{id}/search', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function search(int $id, Request $r): JsonResponse
    {
        $a = $this->account($id);
        $q = trim((string) $r->query->get('q'));
        if (mb_strlen($q) < 2) {
            return new JsonResponse([]);
        }
        $g = $this->mail->gateway($a);
        $order = ['in' => 0, 'se' => 1, 'ar' => 2, '' => 3, 'dr' => 4];
        $folders = array_values(array_filter($g->folders($a), static fn ($f) => !\in_array($f['special'], ['sp', 'tr'], true)));
        usort($folders, static fn ($x, $y) => ($order[$x['special']] ?? 3) <=> ($order[$y['special']] ?? 3));
        $hits = [];
        $start = microtime(true);
        foreach ($folders as $f) {
            if (\count($hits) >= 5 || microtime(true) - $start > 8) {
                break;
            }
            try {
                foreach (Threads::group($g->list($a, $f['path'], 1, 10, 'all', $q)['items']) as $t) {
                    $hits[$t['thread']] ??= $t + ['folder' => $f['path']];
                }
            } catch (\Throwable) {
            }
        }

        return new JsonResponse(\array_slice(array_values($hits), 0, 5));
    }

    #[Route('/{id}/thread', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function thread(int $id, Request $r): JsonResponse
    {
        $a = $this->account($id);
        $g = $this->mail->gateway($a);
        $folder = (string) $r->query->get('folder', 'INBOX');
        $uids = array_map('intval', explode(',', (string) $r->query->get('uids', '')));
        $images = $r->query->getBoolean('images');
        // peek: nur ansehen (automatisch geöffnet), nicht als gelesen markieren
        $peek = $r->query->getBoolean('peek');
        $trusted = array_map(static fn (TrustedSender $t) => $t->getAddress(), $this->em->getRepository(TrustedSender::class)->findBy(['member' => $this->me()]));
        $msgs = [];
        foreach ($uids as $uid) {
            $m = $g->message($a, $folder, $uid, !$peek);
            if (null !== $m) {
                $m['folder'] = $folder;
                $msgs[] = $m;
            }
        }
        if (!$msgs) {
            return $this->fail('Diese Mail gibt es nicht mehr.', 404);
        }
        // Eigene Antworten aus „Gesendet“ dazunehmen
        $sent = $this->mail->special($a, 'se');
        if (null !== $sent && $sent !== $folder) {
            foreach ($g->findBySubject($a, $sent, Threads::normSubject($msgs[0]['subject'])) as $s) {
                if (Threads::key($s) === Threads::key($msgs[0])) {
                    $full = $g->message($a, $sent, (int) $s['uid'], false);
                    if (null !== $full) {
                        $full['folder'] = $sent;
                        $msgs[] = $full;
                    }
                }
            }
        }
        usort($msgs, static fn ($x, $y) => strcmp($x['date'], $y['date']));
        $sentBy = [];
        if ($a->isShared()) {
            foreach ($this->em->getRepository(MailSentBy::class)->findBy(['account' => $a, 'messageId' => array_column($msgs, 'messageId')]) as $s) {
                $sentBy[$s->getMessageId()] = $s->getMember()?->getId();
            }
        }
        $out = [];
        $blocked = 0;
        foreach ($msgs as $m) {
            $allow = $images || \in_array($m['fromAddr'], $trusted, true);
            $base = \sprintf('/api/mail/%d/cid?folder=%s&uid=%d&cid=', $a->getId(), rawurlencode($m['folder']), $m['uid']);
            $html = '' !== $m['html'] ? $this->mail->sanitize($m['html'], $allow, $base) : ['html' => nl2br(htmlspecialchars($m['text'])), 'blocked' => 0];
            $blocked += $html['blocked'];
            unset($m['text']);
            $m['html'] = $html['html'];
            $m['sentBy'] = $sentBy[$m['messageId']] ?? null;
            $out[] = $m;
        }
        // Wer hier schon geantwortet hat, schreibt mit diesen Personen: sie kommen zu den Kontakten
        if (\in_array(mb_strtolower($a->getAddress()), array_column($msgs, 'fromAddr'), true)) {
            $people = [];
            foreach ($msgs as $m) {
                foreach ([['name' => $m['from'], 'addr' => $m['fromAddr']], ...$m['to'], ...$m['cc']] as $x) {
                    $people[] = ['name' => (string) $x['name'], 'addr' => (string) ($x['addr'] ?? '')];
                }
            }
            $this->contacts->collect($this->me(), $a, $people);
        }
        $key = Threads::key($msgs[0]);
        $state = $a->isShared() ? $this->stateJson($this->em->getRepository(MailThreadState::class)->findOneBy(['account' => $a, 'threadKey' => $key])) : null;

        return new JsonResponse(['thread' => $key, 'messages' => $out, 'blocked' => $blocked, 'trusted' => \in_array($msgs[0]['fromAddr'], $trusted, true), 'state' => $state]);
    }

    /** Inhalt einer Nachricht als eigene Seite für einen abgeschotteten Rahmen (ohne Skripte, Bilder nur nach Freigabe) */
    #[Route('/{id}/body', name: 'mail_body', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function messageBody(int $id, Request $r): Response
    {
        $a = $this->account($id);
        $folder = (string) $r->query->get('folder');
        $uid = $r->query->getInt('uid');
        $m = $this->mail->gateway($a)->message($a, $folder, $uid, false);
        if (null === $m) {
            throw $this->createNotFoundException();
        }
        $trusted = null !== $this->em->getRepository(TrustedSender::class)->findOneBy(['member' => $this->me(), 'address' => $m['fromAddr']]);
        $allow = $r->query->getBoolean('images') || $trusted;
        $base = \sprintf('/api/mail/%d/cid?folder=%s&uid=%d&cid=', $a->getId(), rawurlencode($folder), $uid);
        $html = '' !== $m['html'] ? MailHistory::html($this->mail->sanitize($m['html'], $allow, $base, true)['html']) : MailHistory::text($m['text']);
        $dark = $r->query->getBoolean('dark');
        $page = '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="robots" content="noindex"><base target="_blank"><style>'.($dark ? ':root{color-scheme:dark}' : ':root{color-scheme:light}')
            .'html,body{margin:0;padding:0;background:transparent;overflow:hidden}body{font:14.5px/1.55 system-ui,-apple-system,"Segoe UI",Ubuntu,sans-serif;color:'.($dark ? '#e6e5e1' : '#1b1b1a').';overflow-wrap:anywhere}'
            .'img{max-width:100%;height:auto}img[data-blocked]{display:none}a{color:'.($dark ? '#f08a5d' : '#c7410f').'}table{max-width:100%}pre{white-space:pre-wrap}'
            .self::historyCss($dark)
            .'</style></head><body>'.$html; // ohne schließende Tags: so bleibt die Entwickler-Leiste draußen
        $resp = new Response($page, 200, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'private, no-store']);
        $resp->headers->set('Content-Security-Policy', "default-src 'none'; img-src 'self' data: ".($allow ? 'https: http:' : '')."; style-src 'unsafe-inline'; font-src 'self' data:; frame-ancestors 'self'; base-uri 'none'; form-action 'none'");
        $resp->headers->set('X-Frame-Options', 'SAMEORIGIN');

        return $resp;
    }

    /** Verlauf als Karten, Signaturen abgesetzt (siehe MailHistory) */
    private static function historyCss(bool $dark): string
    {
        [$line, $muted, $card, $avBg, $avFg] = $dark ? ['#34342f', '#a29e96', '#1d1d1b', '#2e2e2b', '#cfcbc3'] : ['#e6e3de', '#77736c', '#f7f6f4', '#ebe8e3', '#5f5b54'];

        return 'blockquote{margin:8px 0;padding-left:12px;border-left:3px solid '.$line.';color:'.$muted.'}'
            .'.ws-sig{margin-top:14px;padding-top:10px;border-top:1px solid '.$line.';color:'.$muted.';font-size:13px;line-height:1.5}'
            .'details.ws-hist{margin-top:16px}'
            .'.ws-hist>summary{display:inline-flex;align-items:center;gap:6px;height:28px;padding:0 12px;border:1px solid '.$line.';border-radius:14px;color:'.$muted.';font-size:12.5px;cursor:pointer;list-style:none;user-select:none}'
            .'.ws-hist>summary::-webkit-details-marker,.ws-qsig>summary::-webkit-details-marker{display:none}'
            .'.ws-hist>summary::before{content:"\\2022\\2022\\2022";letter-spacing:1px;font-size:9px}'
            .'.ws-hist[open]>summary::before{content:none}'
            .'.ws-less{display:none}.ws-hist[open] .ws-less{display:inline}.ws-hist[open] .ws-more{display:none}'
            .'.ws-card{margin-top:10px;padding:10px 14px;border:1px solid '.$line.';border-radius:10px;background:'.$card.'}'
            .'.ws-head{display:flex;align-items:center;gap:8px;margin-bottom:6px;font-size:13px;min-width:0}'
            .'.ws-head b{font-weight:600;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;min-width:0}'
            .'.ws-av{width:22px;height:22px;border-radius:50%;background:'.$avBg.';color:'.$avFg.';display:inline-flex;align-items:center;justify-content:center;font-size:11px;font-weight:600;flex:none}'
            .'.ws-date{margin-left:auto;padding-left:8px;color:'.$muted.';font-size:12px;white-space:nowrap}'
            .'.ws-body{font-size:13.5px}'
            .'.ws-qsig{margin-top:6px;color:'.$muted.';font-size:12.5px;line-height:1.5}'
            .'.ws-qsig>summary{display:inline-block;font-size:12px;cursor:pointer;list-style:none;user-select:none}'
            .'.ws-qsig>summary::after{content:" \\203A"}.ws-qsig[open]>summary::after{content:" \\2039"}'
            .'@media print{.ws-hist>summary{display:none}}';
    }

    #[Route('/{id}/attachment', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function attachment(int $id, Request $r): Response
    {
        $a = $this->account($id);
        $att = $this->mail->gateway($a)->attachment($a, (string) $r->query->get('folder'), $r->query->getInt('uid'), $r->query->getInt('index'));
        if (null === $att) {
            throw $this->createNotFoundException();
        }
        $resp = new Response($att['data']);
        $inline = $r->query->getBoolean('view') && \in_array($att['mime'], ['application/pdf', 'image/png', 'image/jpeg', 'image/gif', 'text/plain'], true);
        $resp->headers->set('Content-Type', $att['mime'] ?: 'application/octet-stream');
        $name = $att['name'] ?: 'Anhang';
        // Ersatzname nur aus ASCII-Zeichen für ältere Programme, Endung bleibt erhalten
        $ascii = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '_', (string) (iconv('UTF-8', 'ASCII//TRANSLIT', $name) ?: $name)), '_') ?: 'Anhang';
        $resp->headers->set('Content-Disposition', $resp->headers->makeDisposition($inline ? ResponseHeaderBag::DISPOSITION_INLINE : ResponseHeaderBag::DISPOSITION_ATTACHMENT, $name, $ascii));
        // PDF braucht den eingebauten Betrachter des Browsers; alles andere läuft abgeschottet
        $resp->headers->set('Content-Security-Policy', 'application/pdf' === $att['mime'] ? "default-src 'none'; object-src 'self'; img-src 'self' data:; style-src 'unsafe-inline'" : "default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox");

        return $resp;
    }

    /** Eingebettete Bilder (cid:) einer Mail */
    #[Route('/{id}/cid', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function cid(int $id, Request $r): Response
    {
        $a = $this->account($id);
        $g = $this->mail->gateway($a);
        $folder = (string) $r->query->get('folder');
        $uid = $r->query->getInt('uid');
        $m = $g->message($a, $folder, $uid, false);
        foreach ($m['attachments'] ?? [] as $att) {
            if ($att['cid'] === (string) $r->query->get('cid')) {
                $x = $g->attachment($a, $folder, $uid, (int) $att['index']);
                if (null !== $x && str_starts_with($x['mime'], 'image/')) {
                    return new Response($x['data'], 200, ['Content-Type' => $x['mime'], 'Cache-Control' => 'private, max-age=3600']);
                }
            }
        }
        throw $this->createNotFoundException();
    }

    #[Route('/{id}/action', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function action(int $id, Request $r): JsonResponse
    {
        $a = $this->account($id);
        $g = $this->mail->gateway($a);
        $b = $this->body($r);
        $folder = (string) ($b['folder'] ?? 'INBOX');
        $uids = array_values(array_map('intval', (array) ($b['uids'] ?? [])));
        $act = (string) ($b['action'] ?? '');
        $role = ['archive' => 'ar', 'spam' => 'sp', 'trash' => 'tr', 'inbox' => 'in'][$act] ?? null;
        $moved = ['folder' => null, 'uids' => []];
        $state = $a->isShared() && isset($b['thread']) ? $this->threadState($a, (string) $b['thread']) : null;
        $prev = $state ? ['status' => $state->getStatus(), 'by' => $state->getPerson()?->getId()] : null;
        try {
            if ('read' === $act || 'unread' === $act) {
                $g->setSeen($a, $folder, $uids, 'read' === $act);
            } elseif ('delete' === $act) {
                $g->delete($a, $folder, $uids);
            } elseif ('move' === $act || null !== $role) {
                $target = 'move' === $act ? (string) $b['target'] : ($this->mail->special($a, (string) $role) ?? ('inbox' === $act ? 'INBOX' : throw new \RuntimeException('Ordner fehlt')));
                $moved = ['folder' => $target, 'uids' => $g->move($a, $folder, $uids, $target)];
            } else {
                throw new \RuntimeException('Unbekannt');
            }
        } catch (\Throwable) {
            return $this->fail('Das hat nicht geklappt. Bitte versuche es noch einmal.', 502);
        }
        // Gemeinsames Postfach: „Erledigt“ legt ab und setzt den Stand; Rückgängig stellt den vorigen Stand her
        if (null !== $state && 'archive' === $act) {
            $state->setStatus('done', $this->me());
        }
        if (null !== $state && isset($b['restore']['status'])) {
            $by = isset($b['restore']['by']) ? $this->em->find(Member::class, (int) $b['restore']['by']) : null;
            $state->setStatus((string) $b['restore']['status'], $by);
        }
        $this->em->flush();

        return new JsonResponse(['ok' => true, 'moved' => $moved, 'prev' => $prev]);
    }

    /** Externe Bilder bei diesem Absender immer laden */
    #[Route('/trust', methods: ['POST'])]
    public function trust(Request $r): JsonResponse
    {
        $addr = mb_strtolower(trim((string) ($this->body($r)['address'] ?? '')));
        if ('' !== $addr && null === $this->em->getRepository(TrustedSender::class)->findOneBy(['member' => $this->me(), 'address' => $addr])) {
            $this->em->persist(new TrustedSender($this->me(), $addr));
            $this->em->flush();
        }

        return new JsonResponse(['ok' => true]);
    }

    #[Route('/trust', methods: ['GET'])]
    public function trusted(): JsonResponse
    {
        return new JsonResponse(array_map(static fn (TrustedSender $t) => ['id' => $t->getId(), 'address' => $t->getAddress()], $this->em->getRepository(TrustedSender::class)->findBy(['member' => $this->me()])));
    }

    #[Route('/trust/{tid}', methods: ['DELETE'], requirements: ['tid' => '\d+'])]
    public function untrust(int $tid): JsonResponse
    {
        $t = $this->em->getRepository(TrustedSender::class)->findOneBy(['id' => $tid, 'member' => $this->me()]);
        if ($t) {
            $this->em->remove($t);
            $this->em->flush();
        }

        return new JsonResponse(['ok' => true]);
    }

    // ---------- Schreiben ----------

    #[Route('/upload', methods: ['POST'])]
    public function upload(Request $r): JsonResponse
    {
        $f = $r->files->get('file');
        if (null === $f || !$f->isValid()) {
            return $this->fail('Die Datei ist zu groß oder ließ sich nicht hochladen. Erlaubt sind bis zu 25 MB.');
        }
        if ($f->getSize() > 25 * 1024 * 1024) {
            return $this->fail('Anhänge dürfen höchstens 25 MB groß sein.');
        }

        return new JsonResponse($this->mail->storeUpload($this->me(), $f->getPathname(), $f->getClientOriginalName(), $f->getClientMimeType()));
    }

    #[Route('/{id}/send', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function send(int $id, Request $r): JsonResponse
    {
        $a = $this->account($id);
        $b = $this->body($r);
        $list = static fn ($v) => array_values(array_filter(array_map('trim', \is_array($v) ? $v : explode(',', (string) $v))));
        $to = $list($b['to'] ?? []);
        if (!$to) {
            return $this->fail('Bitte gib mindestens einen Empfänger an.');
        }
        foreach ([...$to, ...$list($b['cc'] ?? []), ...$list($b['bcc'] ?? [])] as $x) {
            $addr = preg_match('/<([^>]+)>/', $x, $m) ? $m[1] : $x;
            if (!filter_var(trim($addr), FILTER_VALIDATE_EMAIL)) {
                return $this->fail('„'.$x.'“ ist keine gültige Adresse.');
            }
        }
        $res = $this->mail->send($a, $this->me(), [
            'to' => $to, 'cc' => $list($b['cc'] ?? []), 'bcc' => $list($b['bcc'] ?? []),
            'subject' => trim((string) ($b['subject'] ?? '')), 'html' => (string) ($b['html'] ?? ''),
            'inReplyTo' => (string) ($b['inReplyTo'] ?? ''), 'references' => array_map('strval', (array) ($b['references'] ?? [])),
            'attachments' => array_map('strval', (array) ($b['attachments'] ?? [])),
            'extra' => $this->forwarded($a, $b['forward'] ?? null),
        ]);
        $this->contacts->collect($this->me(), $a, array_map(static fn ($x) => preg_match('/^\s*"?([^"<]*)"?\s*<([^>]+)>/', $x, $m) ? ['name' => trim($m[1]), 'addr' => $m[2]] : ['name' => '', 'addr' => $x], [...$to, ...$list($b['cc'] ?? []), ...$list($b['bcc'] ?? [])]));
        if ($a->isShared() && isset($b['thread'])) {
            $s = $this->threadState($a, (string) $b['thread']);
            $s->unlock();
            $s->setStatus('answered', $this->me());
            $this->em->flush();
        }

        return new JsonResponse($res);
    }

    /** Entwurf speichern: ersetzt den vorigen Stand im Ordner „Entwürfe“ */
    #[Route('/{id}/draft', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function draft(int $id, Request $r): JsonResponse
    {
        $a = $this->account($id);
        $b = $this->body($r);
        $g = $this->mail->gateway($a);
        $drafts = $this->mail->special($a, 'dr');
        if (null === $drafts) {
            return $this->fail('Es gibt keinen Ordner für Entwürfe.', 409);
        }
        $msgId = $this->mail->appendDraft($a, $drafts, [
            'to' => array_values(array_filter(array_map('trim', (array) ($b['to'] ?? [])))), 'cc' => array_values(array_filter(array_map('trim', (array) ($b['cc'] ?? [])))),
            'subject' => trim((string) ($b['subject'] ?? '')), 'html' => (string) ($b['html'] ?? ''),
        ]);
        if (!empty($b['uid'])) {
            $g->delete($a, $drafts, [(int) $b['uid']]);
        }
        $uid = null;
        foreach ($g->list($a, $drafts, 1, 20, 'all', '')['items'] as $m) {
            if ($m['messageId'] === $msgId) {
                $uid = $m['uid'];
            }
        }
        if ($a->isShared() && isset($b['thread'])) {
            $this->threadState($a, (string) $b['thread'])->lock($this->me());
            $this->em->flush();
        }

        return new JsonResponse(['uid' => $uid, 'folder' => $drafts]);
    }

    #[Route('/{id}/draft', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function dropDraft(int $id, Request $r): JsonResponse
    {
        $a = $this->account($id);
        $drafts = $this->mail->special($a, 'dr');
        if (null !== $drafts && $r->query->getInt('uid') > 0) {
            $this->mail->gateway($a)->delete($a, $drafts, [$r->query->getInt('uid')]);
        }

        return new JsonResponse(['ok' => true]);
    }

    /**
     * Anhänge der weitergeleiteten Mail
     *
     * @return list<array{name: string, mime: string, data: string}>
     */
    private function forwarded(MailAccount $a, mixed $f): array
    {
        if (!\is_array($f) || empty($f['index'])) {
            return [];
        }
        $out = [];
        foreach ((array) $f['index'] as $i) {
            $x = $this->mail->gateway($a)->attachment($a, (string) ($f['folder'] ?? ''), (int) ($f['uid'] ?? 0), (int) $i);
            if (null !== $x) {
                $out[] = $x;
            }
        }

        return $out;
    }

    // ---------- Gemeinsames Postfach: Sperre ----------

    #[Route('/{id}/lock', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function lock(int $id, Request $r): JsonResponse
    {
        $a = $this->account($id);
        $b = $this->body($r);
        $s = $this->threadState($a, (string) ($b['thread'] ?? ''));
        $me = $this->me();
        $mode = (string) ($b['mode'] ?? 'lock');
        if ('unlock' === $mode) {
            if ($s->getLockedBy() === $me) {
                $s->unlock();
            }
        } elseif ('lock' === $mode || 'beat' === $mode) {
            if ($s->isLive() && $s->getLockedBy() !== $me) {
                return $this->fail(($s->getLockedBy()?->getFirstName() ?? 'Jemand').' antwortet gerade.', 409);
            }
            if (!$s->isLive() && null !== $s->getLockedBy() && $s->getLockedBy() !== $me && 'lock' === $mode && empty($b['takeover'])) {
                return $this->fail('Es gibt einen angefangenen Entwurf von '.$s->getLockedBy()->getFirstName().'.', 409);
            }
            $s->lock($me);
        }
        $this->em->flush();

        return new JsonResponse($this->stateJson($s));
    }

    private function threadState(MailAccount $a, string $key): MailThreadState
    {
        $s = $this->em->getRepository(MailThreadState::class)->findOneBy(['account' => $a, 'threadKey' => $key]);
        if (null === $s) {
            $s = new MailThreadState($a, mb_substr($key, 0, 200));
            $this->em->persist($s);
        }

        return $s;
    }

    private function account(int $id): MailAccount
    {
        $a = $this->em->find(MailAccount::class, $id);
        if (!$a instanceof MailAccount || !$this->mail->canUse($this->me(), $a)) {
            throw $this->createNotFoundException();
        }

        return $a;
    }
}
