<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Controller;

use Apacheborys\KeycloakBridgeCore\Events\WebhookRequestHandler;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * The webhook route of keycloak-event-delivery's http transport (TDD-004 §4.9). The answers are the core's
 * WebhookRequestHandler's: 200 dispatched or duplicate (delivered); 401 bad signature, 400 not an envelope, 413 too
 * large (dead); 500 a handler failed (retried later).
 */
final readonly class KeycloakEventWebhookController
{
    public function __construct(private WebhookRequestHandler $handler) {}

    public function __invoke(Request $request): JsonResponse
    {
        $outcome = $this->handler->handle(
            $request->headers->get('Content-Length'),
            static fn(): string => $request->getContent(),
            $request->headers->get(WebhookRequestHandler::SIGNATURE_HEADER),
            $request->headers->get(WebhookRequestHandler::EVENT_ID_HEADER),
        );

        return new JsonResponse($outcome->getBody(), $outcome->getStatusCode());
    }
}
