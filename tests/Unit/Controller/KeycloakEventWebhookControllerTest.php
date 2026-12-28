<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Unit\Controller;

use Apacheborys\KeycloakBridgeCore\Events\KeycloakEventHandler;
use Apacheborys\KeycloakBridgeCore\Events\Psr14EventSink;
use Apacheborys\KeycloakBridgeCore\Events\WebhookRequestHandler;
use Apacheborys\KeycloakPhpClient\Webhook\WebhookSignatureVerifier;
use Apacheborys\SymfonyKeycloakBridgeBundle\Controller\KeycloakEventWebhookController;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Event\Envelopes;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Event\RecordingDispatcher;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\InMemoryLogger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;

final class KeycloakEventWebhookControllerTest extends TestCase
{
    private RecordingDispatcher $dispatcher;
    private InMemoryLogger $logger;

    public function testDispatchesASignedEventAndAcknowledgesADuplicate(): void
    {
        $controller = $this->controller();
        $body = Envelopes::body();

        $first = $controller($this->request($body));
        $second = $controller($this->request($body));

        self::assertSame(200, $first->getStatusCode());
        self::assertSame('{"status":"dispatched"}', $first->getContent());
        self::assertSame(200, $second->getStatusCode());
        self::assertSame('{"status":"duplicate"}', $second->getContent());
        self::assertCount(1, $this->dispatcher->events);
    }

    public function testAcceptsThePreviousSecretDuringARotation(): void
    {
        $body = Envelopes::body();
        $response = $this->controller(['new-secret-0123456789', Envelopes::SECRET])($this->request($body));

        self::assertSame(200, $response->getStatusCode());
    }

    public function testRefusesABadSignatureWith401AndItsReason(): void
    {
        $response = $this->controller()($this->request(Envelopes::body(), 'another-secret-0123456789'));

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('{"error":"signature_mismatch"}', $response->getContent());
        self::assertSame([], $this->dispatcher->events);
        self::assertSame(
            [[
                'level' => 'warning',
                'message' => 'Keycloak event refused: signature {reason}',
                'context' => ['reason' => 'mismatch'],
            ]],
            $this->logger->records,
        );
    }

    public function testRefusesAMissingSignature(): void
    {
        $request = Request::create('/keycloak/events', 'POST', content: Envelopes::body());

        $response = $this->controller()($request);

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('{"error":"signature_malformed"}', $response->getContent());
    }

    public function testRefusesASignedBodyThatIsNotAnEnvelopeWith400(): void
    {
        $response = $this->controller()($this->request('{"specversion":"2"}'));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('{"error":"malformed_envelope"}', $response->getContent());
        self::assertSame('warning', $this->logger->records[0]['level']);
        self::assertSame('Keycloak event refused: {error}', $this->logger->records[0]['message']);
        self::assertSame('Unsupported envelope specversion: 2', $this->logger->records[0]['context']['error'] ?? null);
        self::assertArrayHasKey('event_id', $this->logger->records[0]['context']);
    }

    public function testRefusesBodiesOver64KiBWith413BeforeCheckingThem(): void
    {
        $response = $this->controller()($this->request(str_repeat('x', 65_537)));
        $atTheLimit = $this->controller()($this->request(str_repeat('x', 65_536)));

        self::assertSame(413, $response->getStatusCode());
        self::assertSame('{"error":"too_large"}', $response->getContent());
        self::assertSame(400, $atTheLimit->getStatusCode());

        $declared = $this->request('{}');
        $declared->headers->set('Content-Length', '65537');
        $declaredAtTheLimit = $this->request('{}');
        $declaredAtTheLimit->headers->set('Content-Length', '65536');
        self::assertSame('{"error":"too_large"}', $this->controller()($declared)->getContent());
        self::assertSame(400, $this->controller()($declaredAtTheLimit)->getStatusCode());

        // A body longer than its header says is still measured.
        $lying = $this->request(str_repeat('x', 65_537));
        $lying->headers->set('Content-Length', '10');
        self::assertSame(413, $this->controller()($lying)->getStatusCode());
    }

    public function testAnswers500WhenAHandlerFailsAndNeverLogsTheBody(): void
    {
        $dispatcher = new RecordingDispatcher();
        $dispatcher->failures = 1;
        $body = Envelopes::body('e-9');

        $response = $this->controller(dispatcher: $dispatcher)($this->request($body, eventId: 'e-9'));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('{"error":"handler_failed"}', $response->getContent());
        self::assertStringContainsString('RuntimeException', $this->logs());
        self::assertStringNotContainsString('specversion', $this->logs());
        self::assertStringContainsString('e-9', $this->logs());
        self::assertSame('error', $this->logger->records[0]['level']);
        self::assertSame('RuntimeException', $this->logger->records[0]['context']['class'] ?? null);
        self::assertArrayHasKey('exception', $this->logger->records[0]['context']);
    }

    public function testWorksWithoutALogger(): void
    {
        $handler = new KeycloakEventHandler(new ArrayAdapter(), new Psr14EventSink(new RecordingDispatcher()));
        $controller = new KeycloakEventWebhookController(
            new WebhookRequestHandler(new WebhookSignatureVerifier(), [Envelopes::SECRET], $handler),
        );

        $response = $controller($this->request(Envelopes::body(), 'wrong-secret-0123456789'));
        $malformed = $controller($this->request('{}'));

        self::assertSame(401, $response->getStatusCode());
        self::assertSame(400, $malformed->getStatusCode());

        $failing = new RecordingDispatcher();
        $failing->failures = 1;
        $handler = new KeycloakEventHandler(new ArrayAdapter(), new Psr14EventSink($failing));
        $controller = new KeycloakEventWebhookController(
            new WebhookRequestHandler(new WebhookSignatureVerifier(), [Envelopes::SECRET], $handler),
        );
        self::assertSame(500, $controller($this->request(Envelopes::body()))->getStatusCode());
    }

    /**
     * @param list<string> $secrets
     */
    private function controller(
        array $secrets = [Envelopes::SECRET],
        ?RecordingDispatcher $dispatcher = null,
    ): KeycloakEventWebhookController {
        $this->dispatcher = $dispatcher ?? new RecordingDispatcher();
        $this->logger = new InMemoryLogger();

        return new KeycloakEventWebhookController(new WebhookRequestHandler(
            new WebhookSignatureVerifier(),
            $secrets,
            new KeycloakEventHandler(new ArrayAdapter(), new Psr14EventSink($this->dispatcher)),
            $this->logger,
        ));
    }

    private function request(string $body, string $secret = Envelopes::SECRET, ?string $eventId = null): Request
    {
        $request = Request::create('/keycloak/events', 'POST', content: $body);
        $request->headers->set(WebhookSignatureVerifier::HEADER, Envelopes::signature($body, time(), $secret));
        if ($eventId !== null) {
            $request->headers->set('X-Keycloak-Event-Id', $eventId);
        }

        return $request;
    }

    private function logs(): string
    {
        return json_encode($this->logger->records, JSON_THROW_ON_ERROR);
    }
}
