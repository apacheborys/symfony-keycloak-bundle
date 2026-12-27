<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Integration;

use Apacheborys\KeycloakPhpClient\Event\UserCreated;
use Apacheborys\KeycloakPhpClient\Webhook\WebhookSignatureVerifier;
use Apacheborys\SymfonyKeycloakBridgeBundle\Event\KeycloakEventHandler;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Kernel\EventsKernel;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Kernel\TestKernel;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Event\Envelopes;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Event\RecordingListener;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouterInterface;

final class KeycloakEventsContainerTest extends TestCase
{
    public function testTheRouteVerifiesDeduplicatesAndDispatchesToListeners(): void
    {
        $kernel = new EventsKernel(['enabled' => true, 'secrets' => [Envelopes::SECRET], 'path' => '/hooks/kc']);
        $kernel->boot();
        $body = Envelopes::body('e-int');

        $first = $kernel->handle($this->request('/hooks/kc', $body));
        $again = $kernel->handle($this->request('/hooks/kc', $body));
        $forged = $kernel->handle($this->request('/hooks/kc', $body, 'forged-secret-0123456789'));

        self::assertSame(200, $first->getStatusCode(), (string) $first->getContent());
        self::assertSame('{"status":"duplicate"}', $again->getContent());
        self::assertSame(401, $forged->getStatusCode());
        $listener = $kernel->getContainer()->get(RecordingListener::class);
        self::assertInstanceOf(RecordingListener::class, $listener);
        self::assertCount(1, $listener->events);
        self::assertInstanceOf(UserCreated::class, $listener->events[0]);

        self::assertSame(405, $kernel->handle(Request::create('/hooks/kc'))->getStatusCode());
        $kernel->shutdown();
    }

    public function testRegistersTheCommandsAndNoRouteWithoutSecrets(): void
    {
        $kernel = new EventsKernel([
            'enabled' => true,
            'catch_up' => ['enabled' => true, 'client_id' => 'events-reader', 'client_secret' => 'reader-secret'],
        ]);
        $kernel->boot();
        $application = new Application($kernel);

        self::assertTrue($application->has('keycloak:events:catch-up'));
        self::assertTrue($application->has('keycloak:events:reconcile'));
        $router = $kernel->getContainer()->get('router');
        self::assertInstanceOf(RouterInterface::class, $router);
        self::assertNull($router->getRouteCollection()->get('keycloak_bridge.events.webhook'));
        $kernel->shutdown();
    }

    public function testCatchUpIsOffUnlessEnabledAndEventsAreOffByDefault(): void
    {
        $kernel = new EventsKernel(['enabled' => true]);
        $kernel->boot();
        $application = new Application($kernel);
        self::assertFalse($application->has('keycloak:events:catch-up'));
        self::assertTrue($application->has('keycloak:events:reconcile'));
        $kernel->shutdown();

        $plain = new TestKernel('test', false);
        $plain->boot();
        self::assertFalse(new Application($plain)->has('keycloak:events:reconcile'));
        self::assertFalse($plain->getContainer()->has(KeycloakEventHandler::class));
        $plain->shutdown();
    }

    public function testCatchUpNeedsItsOwnClient(): void
    {
        $kernel = new EventsKernel(
            ['enabled' => true, 'catch_up' => ['enabled' => true, 'client_id' => 'events-reader']],
        );

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageIsOrContains('events.catch_up needs client_id and client_secret');
        $kernel->boot();
    }

    public function testNeedsACachePool(): void
    {
        $kernel = new EventsKernel(['enabled' => true], ['cache_pool' => null]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageIsOrContains('keycloak_bridge.events needs a cache pool');
        $kernel->boot();
    }

    private function request(string $path, string $body, string $secret = Envelopes::SECRET): Request
    {
        $request = Request::create($path, 'POST', content: $body);
        $request->headers->set(WebhookSignatureVerifier::HEADER, Envelopes::signature($body, time(), $secret));

        return $request;
    }
}
