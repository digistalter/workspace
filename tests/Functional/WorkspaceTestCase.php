<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Member;
use App\Entity\WorkspaceSettings;
use App\Install\InstallState;
use App\Security\Crypto;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

abstract class WorkspaceTestCase extends WebTestCase
{
    protected KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $c = static::getContainer();
        /** @var Connection $db */
        $db = $c->get(Connection::class);
        $db->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        foreach (['audit_log', 'invitations', 'member_sessions', 'members', 'workspace', 'rememberme_token', 'sessions', 'events', 'event_attendees', 'workplace', 'mail_accounts', 'shared_access', 'mail_threads', 'mail_sent_by', 'mail_outbox', 'trusted_senders', 'contacts', 'passkeys', 'event_guests', 'task_templates', 'block_tasks', 'subscriptions', 'subscription_events', 'notes', 'note_shares', 'tasks', 'mail_rules', 'booking_links'] as $t) {
            $db->executeStatement('TRUNCATE TABLE '.$t);
        }
        $db->executeStatement('SET FOREIGN_KEY_CHECKS=1');
        /** @var InstallState $state */
        $state = $c->get(InstallState::class);
        if (!is_dir(\dirname($state->lockFile()))) {
            mkdir(\dirname($state->lockFile()), 0777, true);
        }
        file_put_contents($state->lockFile(), 'test');
        Crypto::createKey();
        // Bremsen (Anmeldung, zweiter Faktor) zwischen den Tests zurücksetzen
        $c->get('cache.rate_limiter')->clear();
        $em = $this->em();
        $ws = new WorkspaceSettings();
        $em->persist($ws);
        $em->flush();
    }

    protected function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    protected function member(string $login, string $role = Member::ROLE_USER, string $password = 'test-passwort-123', ?string $totp = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'): Member
    {
        $m = new Member(ucfirst($login).' Test', $login, Member::COLORS[0], $role);
        $m->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($m, $password));
        $m->setTotpSecret($totp);
        $em = $this->em();
        $em->persist($m);
        $em->flush();

        return $m;
    }

    /** @return array<string, mixed> */
    protected function api(string $method, string $url, ?array $body = null, bool $header = true): array
    {
        $this->client->request($method, $url, server: array_filter(['HTTP_X_WORKSPACE' => $header ? '1' : null, 'CONTENT_TYPE' => 'application/json']), content: null === $body ? null : (string) json_encode($body));

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    protected function httpStatus(): int
    {
        return $this->client->getResponse()->getStatusCode();
    }
}
