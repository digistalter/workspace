<?php

declare(strict_types=1);

namespace App\Security\Passkey;

use App\Entity\Member;
use App\Entity\Passkey;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Serializer\Encoder\JsonEncode;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\SerializerInterface;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;

/**
 * Passkeys (WebAuthn): anlegen und beim Anmelden prüfen.
 * Die Optionen einer Zeremonie liegen bis zur Antwort in der Sitzung.
 */
final class PasskeyService
{
    private const CREATE = 'pk_create';
    private const REQUEST = 'pk_request';

    private SerializerInterface $serializer;

    public function __construct(private readonly EntityManagerInterface $em, private readonly string $workspaceName = 'Workspace')
    {
        $this->serializer = (new WebauthnSerializerFactory(AttestationStatementSupportManager::create([NoneAttestationStatementSupport::create()])))->create();
    }

    private function json(object $o): string
    {
        return $this->serializer->serialize($o, 'json', [AbstractObjectNormalizer::SKIP_NULL_VALUES => true, JsonEncode::OPTIONS => JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES]);
    }

    private function factory(Request $r): CeremonyStepManagerFactory
    {
        $f = new CeremonyStepManagerFactory();
        $f->setAllowedOrigins([$r->getSchemeAndHttpHost()]);

        return $f;
    }

    /** @return list<PublicKeyCredentialDescriptor> */
    private function descriptors(Member $m): array
    {
        return array_map(static fn (Passkey $p) => PublicKeyCredentialDescriptor::create('public-key', self::b64d($p->getCredentialId())), $m->getPasskeys());
    }

    /** Optionen zum Anlegen (als JSON für den Browser) */
    public function creationOptions(Member $m, Request $r, string $wsName): string
    {
        $o = PublicKeyCredentialCreationOptions::create(
            PublicKeyCredentialRpEntity::create($wsName ?: $this->workspaceName, $r->getHost()),
            PublicKeyCredentialUserEntity::create($m->getLogin(), 'ws-'.$m->getId(), $m->getName()),
            random_bytes(32),
            [PublicKeyCredentialParameters::createPk(-7), PublicKeyCredentialParameters::createPk(-257), PublicKeyCredentialParameters::createPk(-8)],
            AuthenticatorSelectionCriteria::create(null, AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_PREFERRED, AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_PREFERRED),
            PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            $this->descriptors($m),
            60000,
        );
        $json = $this->json($o);
        $r->getSession()->set(self::CREATE, $json);

        return $json;
    }

    /** Antwort des Browsers prüfen und den Passkey speichern */
    public function register(Member $m, Request $r, string $response, string $name): Passkey
    {
        $opt = (string) $r->getSession()->remove(self::CREATE);
        if ('' === $opt) {
            throw new \RuntimeException('Bitte versuche es noch einmal.');
        }
        $options = $this->serializer->deserialize($opt, PublicKeyCredentialCreationOptions::class, 'json');
        $cred = $this->serializer->deserialize($response, PublicKeyCredential::class, 'json');
        if (!$cred->response instanceof AuthenticatorAttestationResponse) {
            throw new \RuntimeException('Ungültige Antwort.');
        }
        $record = AuthenticatorAttestationResponseValidator::create($this->factory($r)->creationCeremony())->check($cred->response, $options, $r->getHost());
        $p = new Passkey($m, self::b64e($record->publicKeyCredentialId), $this->json($record), mb_substr(trim($name), 0, 60) ?: 'Passkey');
        $this->em->persist($p);
        $this->em->flush();

        return $p;
    }

    /** Optionen zum Bestätigen beim Anmelden */
    public function requestOptions(Member $m, Request $r): string
    {
        $o = PublicKeyCredentialRequestOptions::create(random_bytes(32), $r->getHost(), $this->descriptors($m), AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_PREFERRED, 60000);
        $json = $this->json($o);
        $r->getSession()->set(self::REQUEST, $json);

        return $json;
    }

    public function verify(Member $m, Request $r, string $response): bool
    {
        $opt = (string) $r->getSession()->remove(self::REQUEST);
        if ('' === $opt) {
            return false;
        }
        try {
            $options = $this->serializer->deserialize($opt, PublicKeyCredentialRequestOptions::class, 'json');
            $cred = $this->serializer->deserialize($response, PublicKeyCredential::class, 'json');
            if (!$cred->response instanceof AuthenticatorAssertionResponse) {
                return false;
            }
            $p = $this->em->getRepository(Passkey::class)->findOneBy(['credentialId' => self::b64e($cred->rawId), 'member' => $m]);
            if (null === $p) {
                return false;
            }
            $record = $this->serializer->deserialize($p->getRecord(), CredentialRecord::class, 'json');
            $updated = AuthenticatorAssertionResponseValidator::create($this->factory($r)->requestCeremony())->check($record, $cred->response, $options, $r->getHost(), $cred->response->userHandle);
            $p->used($this->json($updated));
            $this->em->flush();

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    public static function b64e(string $bin): string { return rtrim(strtr(base64_encode($bin), '+/', '-_'), '='); }
    public static function b64d(string $s): string { return (string) base64_decode(strtr($s, '-_', '+/'), true); }
}
