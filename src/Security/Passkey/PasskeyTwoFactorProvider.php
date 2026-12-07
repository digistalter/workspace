<?php

declare(strict_types=1);

namespace App\Security\Passkey;

use App\Entity\Member;
use Scheb\TwoFactorBundle\Security\TwoFactor\AuthenticationContextInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\DefaultTwoFactorFormRenderer;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\TwoFactorFormRendererInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\TwoFactorProviderInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;

/** Zwei-Faktor mit Passkey: Der „Code“ ist die signierte Antwort des Browsers (JSON). */
#[AutoconfigureTag('scheb_two_factor.provider', ['alias' => 'passkey'])]
final class PasskeyTwoFactorProvider implements TwoFactorProviderInterface
{
    public function __construct(private readonly PasskeyService $passkeys, private readonly RequestStack $requests, private readonly Environment $twig) {}

    public function beginAuthentication(AuthenticationContextInterface $context): bool
    {
        $u = $context->getUser();

        return $u instanceof Member && [] !== $u->getPasskeys();
    }

    public function prepareAuthentication(object $user): void {}

    public function validateAuthenticationCode(object $user, string $authenticationCode): bool
    {
        $r = $this->requests->getCurrentRequest();

        return $user instanceof Member && null !== $r && str_starts_with(ltrim($authenticationCode), '{') && $this->passkeys->verify($user, $r, $authenticationCode);
    }

    public function getFormRenderer(): TwoFactorFormRendererInterface
    {
        return new DefaultTwoFactorFormRenderer($this->twig, 'auth/2fa.html.twig');
    }
}
