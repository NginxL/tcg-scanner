<?php

declare(strict_types=1);

namespace App\Tests\Shared\Http;

use App\Shared\Http\ContentSecurityPolicy;
use App\Shared\Http\ContentSecurityPolicySubscriber;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelInterface;

#[CoversClass(ContentSecurityPolicySubscriber::class)]
#[CoversClass(ContentSecurityPolicy::class)]
final class ContentSecurityPolicySubscriberTest extends TestCase
{
    public function testMainResponseGetsThePolicy(): void
    {
        $event = $this->event(new Response(), HttpKernelInterface::MAIN_REQUEST);

        $this->subscriber()->onKernelResponse($event);

        self::assertSame(
            $this->policy()->header($event->getRequest()),
            $event->getResponse()->headers->get('Content-Security-Policy'),
        );
    }

    public function testAnExistingPolicyIsKept(): void
    {
        $response = new Response();
        $response->headers->set('Content-Security-Policy', "default-src 'none'");
        $event = $this->event($response, HttpKernelInterface::MAIN_REQUEST);

        $this->subscriber()->onKernelResponse($event);

        self::assertSame("default-src 'none'", $event->getResponse()->headers->get('Content-Security-Policy'));
    }

    public function testSubRequestsAreLeftAlone(): void
    {
        $event = $this->event(new Response(), HttpKernelInterface::SUB_REQUEST);

        $this->subscriber()->onKernelResponse($event);

        self::assertFalse($event->getResponse()->headers->has('Content-Security-Policy'));
    }

    public function testThePolicyAllowsNeitherInlineCodeNorEval(): void
    {
        $header = $this->policy()->header(new Request());

        self::assertStringNotContainsString('unsafe-', $header);
        self::assertStringContainsString("script-src 'self';", $header);
        // The only nonce is the style nonce of Turbo's progress bar
        self::assertSame(1, substr_count($header, 'nonce-'));
        self::assertMatchesRegularExpression("/style-src 'self' 'nonce-[0-9a-f]{32}';/", $header);
    }

    public function testTheTemplateNonceIsTheNonceOfTheHeader(): void
    {
        $stack = new RequestStack();
        $request = new Request();
        $stack->push($request);
        $policy = new ContentSecurityPolicy($stack);

        self::assertNotSame('', $policy->nonce());
        self::assertStringContainsString("'nonce-" . $policy->nonce() . "'", $policy->header($request));
        self::assertNotSame($policy->nonce(), new ContentSecurityPolicy(new RequestStack())->header(new Request()));
        self::assertSame('', new ContentSecurityPolicy(new RequestStack())->nonce());
    }

    private function policy(): ContentSecurityPolicy
    {
        return new ContentSecurityPolicy(new RequestStack());
    }

    private function subscriber(): ContentSecurityPolicySubscriber
    {
        return new ContentSecurityPolicySubscriber($this->policy());
    }

    /**
     * @param HttpKernelInterface::MAIN_REQUEST|HttpKernelInterface::SUB_REQUEST $type
     */
    private function event(Response $response, int $type): ResponseEvent
    {
        return new ResponseEvent(self::createStub(KernelInterface::class), new Request(), $type, $response);
    }
}
