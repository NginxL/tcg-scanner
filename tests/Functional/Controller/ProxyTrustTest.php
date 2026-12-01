<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Without SYMFONY_TRUSTED_PROXIES no proxy is trusted: a client cannot choose its own IP (and so dodge the login
 * throttling) with an X-Forwarded-For header. The trusted case depends on the container environment and was checked
 * against a running stack.
 */
final class ProxyTrustTest extends WebTestCase
{
    public function testForwardedForIsIgnoredFromAnUntrustedPeer(): void
    {
        $client = self::createClient();
        $client->request(\Symfony\Component\HttpFoundation\Request::METHOD_GET, '/login', server: [
            'REMOTE_ADDR' => '10.9.8.7',
            'HTTP_X_FORWARDED_FOR' => '1.1.1.1',
        ]);

        self::assertSame('10.9.8.7', $client->getRequest()->getClientIp());
    }
}
