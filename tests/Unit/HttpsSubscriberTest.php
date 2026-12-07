<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\EventSubscriber\HttpsSubscriber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class HttpsSubscriberTest extends TestCase
{
    private function target(string $url, string $env = 'prod', bool $force = true, array $server = []): ?string
    {
        $e = new RequestEvent($this->createStub(HttpKernelInterface::class), Request::create($url, server: $server), HttpKernelInterface::MAIN_REQUEST);
        (new HttpsSubscriber($env, $force))->onRequest($e);
        $r = $e->getResponse();

        return $r instanceof RedirectResponse ? $r->getTargetUrl() : null;
    }

    public function testPlainHttpIsRedirectedInProduction(): void
    {
        self::assertSame('https://workspace.example.org/mail?x=1', $this->target('http://workspace.example.org/mail?x=1'));
    }

    public function testExceptions(): void
    {
        self::assertNull($this->target('https://workspace.example.org/mail'));
        self::assertNull($this->target('http://localhost:8000/mail'));
        self::assertNull($this->target('http://workspace.example.org/mail', 'dev'));
        self::assertNull($this->target('http://workspace.example.org/mail', force: false));
        self::assertNull($this->target('http://workspace.example.org/mail', server: ['HTTP_X_FORWARDED_PROTO' => 'https']));
    }
}
