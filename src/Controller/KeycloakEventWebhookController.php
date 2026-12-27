<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Controller;

use Apacheborys\KeycloakPhpClient\Event\EnvelopeException;
use Apacheborys\KeycloakPhpClient\Webhook\WebhookSignatureException;
use Apacheborys\KeycloakPhpClient\Webhook\WebhookSignatureVerifier;
use Apacheborys\SymfonyKeycloakBridgeBundle\Event\KeycloakEventHandler;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The webhook route of keycloak-event-delivery's http transport (TDD-004 §4.9). Answers, which the extension maps:
 * 200 dispatched or duplicate (delivered); 401 bad signature, 400 not an envelope, 413 too large (dead);
 * 500 a handler failed (retried later).
 */
final readonly class KeycloakEventWebhookController
{
    private const int MAX_BODY_BYTES = 65_536;

    /**
     * @param list<string> $secrets the current secret and, during a rotation, the previous one
     */
    public function __construct(
        private WebhookSignatureVerifier $verifier,
        private array $secrets,
        private KeycloakEventHandler $handler,
        private ?LoggerInterface $logger = null,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        // A declared length over the bound is refused before the body is read.
        if ((int) $request->headers->get('Content-Length', '0') > self::MAX_BODY_BYTES) {
            return new JsonResponse(['error' => 'too_large'], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }

        $body = $request->getContent();
        if (strlen($body) > self::MAX_BODY_BYTES) {
            return new JsonResponse(['error' => 'too_large'], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }

        try {
            $this->verifier->verify($body, $request->headers->get(WebhookSignatureVerifier::HEADER), $this->secrets);
        } catch (WebhookSignatureException $exception) {
            $this->logger?->warning('Keycloak event refused: signature {reason}', [
                'reason' => $exception->getReason()->value,
            ]);

            return new JsonResponse(
                ['error' => 'signature_' . $exception->getReason()->value],
                Response::HTTP_UNAUTHORIZED,
            );
        }

        try {
            $handling = $this->handler->handleBody($body);
        } catch (EnvelopeException $exception) {
            $this->logger?->warning('Keycloak event refused: {error}', [
                'error' => $exception->getMessage(),
                'event_id' => $request->headers->get('X-Keycloak-Event-Id'),
            ]);

            return new JsonResponse(['error' => 'malformed_envelope'], Response::HTTP_BAD_REQUEST);
        } catch (Throwable $exception) {
            // The body is never logged: it is signed, but the handler's failure is what matters here.
            $this->logger?->error('Keycloak event handler failed: {class}', [
                'class' => $exception::class,
                'event_id' => $request->headers->get('X-Keycloak-Event-Id'),
                'exception' => $exception,
            ]);

            return new JsonResponse(['error' => 'handler_failed'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return new JsonResponse(['status' => $handling->value]);
    }
}
