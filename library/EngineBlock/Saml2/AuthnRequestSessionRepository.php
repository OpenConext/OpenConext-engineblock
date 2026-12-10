<?php

/**
 * Copyright 2010 SURFnet B.V.
 *
 * Licensed under the Apache License, Version 2.0 (the "License");
 * you may not use this file except in compliance with the License.
 * You may obtain a copy of the License at
 *
 *     http://www.apache.org/licenses/LICENSE-2.0
 *
 * Unless required by applicable law or agreed to in writing, software
 * distributed under the License is distributed on an "AS IS" BASIS,
 * WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
 * See the License for the specific language governing permissions and
 * limitations under the License.
 */

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Exception\SessionNotFoundException;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Session storage for Authentication Requests. Store AuthnRequests and link requests together.
 *
 * Uses the Symfony session bag under three keys:
 *   'SAMLRequest'               — map of requestId => AuthnRequestAnnotationDecorator
 *   'SAMLRequestLinks'          — map of idpRequestId => spRequestId
 *   'SAMLRequestLinkedRequests' — map of idpRequestId => AuthnRequestAnnotationDecorator
 *
 * 'SAMLRequest' is keyed on the ID chosen by the SP and can therefore be overwritten by a later request.
 * Lookups after the IdP has responded must use findLinkedRequest(), which is keyed on the ID generated
 * by EngineBlock and returns the exact request that was sent to the IdP.
 *
 * All methods are safe no-ops when no session is available (unit tests, CLI).
 */
class EngineBlock_Saml2_AuthnRequestSessionRepository
{
    private const string SESSION_KEY_REQUESTS = 'SAMLRequest';
    private const string SESSION_KEY_LINKS    = 'SAMLRequestLinks';
    private const string SESSION_KEY_LINKED_REQUESTS = 'SAMLRequestLinkedRequests';

    private const string SESSION_KEY_PENDING = 'SAMLRequestPending';

    public const int REQUEST_LIFETIME_SECONDS = 1800;

    /**
     * @var RequestStack
     */
    private $requestStack;

    public function __construct(
        RequestStack $requestStack,
        private readonly int $requestLifetimeSeconds = self::REQUEST_LIFETIME_SECONDS,
        private readonly ?LoggerInterface $logger = null
    ) {
        if ($requestLifetimeSeconds <= 0) {
            throw new InvalidArgumentException('saml_request_lifetime_seconds must be a positive integer');
        }
        $this->requestStack = $requestStack;
    }

    /**
     * @param string $requestId
     * @return EngineBlock_Saml2_AuthnRequestAnnotationDecorator|null
     * @throws EngineBlock_Corto_Module_Services_SessionLostException when the stored state is from another release
     * @throws EngineBlock_Corto_Module_Bindings_VerificationException when the stored message cannot be decoded
     */
    public function findRequestById($requestId)
    {
        try {
            $session = $this->requestStack->getSession();
        } catch (SessionNotFoundException $e) {
            return null;
        }

        $request = $session->get(self::SESSION_KEY_REQUESTS, [])[$requestId] ?? null;
        if ($request === null) {
            return null;
        }

        // State that was not written by this release is never trusted; the flow restarts via session-lost feedback.
        if (!$request instanceof EngineBlock_Saml2_AuthnRequestAnnotationDecorator) {
            throw new EngineBlock_Corto_Module_Services_SessionLostException(
                sprintf('Stored request "%s" is not readable by this release', $requestId)
            );
        }
        $request->assertRestored();

        return $request;
    }

    /**
     * @param string|null $requestId
     * @return string|null
     */
    public function findLinkedRequestId($requestId)
    {
        if (!$requestId) {
            return null;
        }

        try {
            $session = $this->requestStack->getSession();
        } catch (SessionNotFoundException $e) {
            return null;
        }

        return $session->get(self::SESSION_KEY_LINKS, [])[$requestId] ?? null;
    }

    /**
     * The SP request that was linked to the request EngineBlock sent to the IdP. Unlike findRequestById(), this
     * lookup is keyed on the ID EngineBlock generated, so a later SP request that reuses an ID cannot replace it.
     *
     * @throws EngineBlock_Corto_Module_Services_SessionLostException when the stored state is from another release
     * @throws EngineBlock_Corto_Module_Bindings_VerificationException when the stored message cannot be decoded
     */
    public function findLinkedRequest(?string $requestId): ?EngineBlock_Saml2_AuthnRequestAnnotationDecorator
    {
        if (!$requestId) {
            return null;
        }

        try {
            $session = $this->requestStack->getSession();
        } catch (SessionNotFoundException $e) {
            return null;
        }

        $request = $session->get(self::SESSION_KEY_LINKED_REQUESTS, [])[$requestId] ?? null;
        if ($request === null) {
            return null;
        }

        // State that was not written by this release is never trusted; the flow restarts via session-lost feedback.
        if (!$request instanceof EngineBlock_Saml2_AuthnRequestAnnotationDecorator) {
            throw new EngineBlock_Corto_Module_Services_SessionLostException(
                sprintf('Linked request "%s" is not readable by this release', $requestId)
            );
        }
        $request->assertRestored();

        return $request;
    }

    /**
     * @param EngineBlock_Saml2_AuthnRequestAnnotationDecorator $spRequest
     * @return $this
     */
    public function store(EngineBlock_Saml2_AuthnRequestAnnotationDecorator $spRequest)
    {
        try {
            $session = $this->requestStack->getSession();
        } catch (SessionNotFoundException $e) {
            return $this;
        }

        $requestId = $spRequest->getId();
        $this->assertNoIssuerConflict($this->findRequestById($requestId), $spRequest);
        $requests = $session->get(self::SESSION_KEY_REQUESTS, []);
        $requests[$requestId] = $spRequest;
        $session->set(self::SESSION_KEY_REQUESTS, $requests);

        return $this;
    }

    /**
     * A request ID in this session may never be reused by a different Service Provider, as the consent and
     * processing state are keyed on the request ID alone. A trusted proxy uses its last RequesterID to identify
     * the Service Provider behind it, so that RequesterID must match as well.
     *
     * @throws EngineBlock_Corto_Module_Bindings_Exception
     */
    public function assertRequestIdNotUsedByOtherIssuer(EngineBlock_Saml2_AuthnRequestAnnotationDecorator $request): void
    {
        $this->assertNoIssuerConflict($this->findRequestById($request->getId()), $request);
    }

    private function assertNoIssuerConflict(
        ?EngineBlock_Saml2_AuthnRequestAnnotationDecorator $existing,
        EngineBlock_Saml2_AuthnRequestAnnotationDecorator $new
    ): void {
        if ($existing === null) {
            return;
        }

        if ($existing->getIssuerValue() !== $new->getIssuerValue()
            || $this->getLastRequesterId($existing) !== $this->getLastRequesterId($new)
        ) {
            throw new EngineBlock_Corto_Module_Bindings_Exception(
                'AuthnRequest ID is already in use in this session by another Service Provider'
            );
        }
    }

    private function getLastRequesterId(EngineBlock_Saml2_AuthnRequestAnnotationDecorator $request): ?string
    {
        $requesterIds = $request->getRequesterIds();

        return empty($requesterIds) ? null : end($requesterIds);
    }

    /**
     * @param EngineBlock_Saml2_AuthnRequestAnnotationDecorator $fromRequest
     * @param EngineBlock_Saml2_AuthnRequestAnnotationDecorator $toRequest
     * @return $this
     */
    public function link(
        EngineBlock_Saml2_AuthnRequestAnnotationDecorator $fromRequest,
        EngineBlock_Saml2_AuthnRequestAnnotationDecorator $toRequest,
        ?string $identityProvider = null
    ) {
        try {
            $session = $this->requestStack->getSession();
        } catch (SessionNotFoundException $e) {
            return $this;
        }

        $links = $session->get(self::SESSION_KEY_LINKS, []);
        $links[$fromRequest->getId()] = $toRequest->getId();
        $session->set(self::SESSION_KEY_LINKS, $links);

        $linkedRequests = $session->get(self::SESSION_KEY_LINKED_REQUESTS, []);
        $linkedRequests[$fromRequest->getId()] = $toRequest;
        $session->set(self::SESSION_KEY_LINKED_REQUESTS, $linkedRequests);

        $issuedAt = $fromRequest->getIssueInstant();
        $expirationCutoff = $issuedAt - $this->requestLifetimeSeconds;
        $pending = array_filter(
            $session->get(self::SESSION_KEY_PENDING, []),
            static fn (mixed $context): bool => is_array($context)
                && is_int($context['issuedAt'] ?? null)
                && $context['issuedAt'] > $expirationCutoff
        );
        $pending[$fromRequest->getId()] = [
            'identityProvider' => $identityProvider,
            'assertionConsumerUrl' => $fromRequest->getAssertionConsumerServiceURL(),
            'issuedAt' => $issuedAt,
        ];
        $session->set(self::SESSION_KEY_PENDING, $pending);

        return $this;
    }

    /**
     * Consume a live request once, while keeping its SP link for subsequent consent/Stepup processing.
     */
    public function consumePendingRequest(string $requestId, string $identityProvider, string $destination, int $now): void
    {
        try {
            $session = $this->requestStack->getSession();
        } catch (SessionNotFoundException $exception) {
            throw new EngineBlock_Corto_Module_Services_SessionLostException('Session lost', EngineBlock_Exception::CODE_NOTICE, $exception);
        }

        $pending = $session->get(self::SESSION_KEY_PENDING, []);
        $context = $pending[$requestId] ?? null;
        if (!is_array($context) || !is_int($context['issuedAt'] ?? null)) {
            throw new EngineBlock_Corto_Module_Services_SessionLostException(
                'The authentication request is no longer pending'
            );
        }

        $elapsedSeconds = $now - $context['issuedAt'];
        if ($elapsedSeconds >= $this->requestLifetimeSeconds) {
            $this->logger?->notice(
                'Pending authentication request expired before IdP response arrived',
                [
                    'request_id' => $requestId,
                    'identity_provider' => $context['identityProvider'] ?? null,
                    'elapsed_seconds' => $elapsedSeconds,
                    'lifetime_seconds' => $this->requestLifetimeSeconds,
                ]
            );
            throw new EngineBlock_Corto_Module_Services_SessionLostException(
                'The authentication request has expired'
            );
        }

        if ($context['issuedAt'] > $now + 60) {
            throw new EngineBlock_Corto_Module_Services_SessionLostException(
                'The authentication request is no longer pending or has expired'
            );
        }

        if (($context['identityProvider'] ?? null) !== $identityProvider
            || ($context['assertionConsumerUrl'] ?? null) !== $destination
        ) {
            throw new EngineBlock_Corto_Module_Bindings_VerificationException(
                'The Response does not match the identity provider and ACS of the pending request'
            );
        }

        unset($pending[$requestId]);
        $session->set(self::SESSION_KEY_PENDING, $pending);
    }
}
