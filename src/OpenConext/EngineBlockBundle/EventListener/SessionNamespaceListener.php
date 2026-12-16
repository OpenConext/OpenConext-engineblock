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

namespace OpenConext\EngineBlockBundle\EventListener;

use EngineBlock_Saml2_MessageAnnotationDecorator;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * A session is only used by the release (storage namespace) that wrote it.
 *
 * @SuppressWarnings(PHPMD.Superglobals) Native Corto sessions keep the marker at the top level.
 *
 * Every nonempty session written by this release carries a namespace marker. A session presented without the expected
 * marker (a reused cookie name, a rollback, or a release with another serialization format) is invalidated before
 * EngineBlock uses any authentication state from it.
 *
 * This is an additional check only: PHP has already deserialized the session data when the marker is read, so it
 * does not prevent cross-version deserialization. That requires separate or purged session storage, as described
 * in docs/session_cutover.md.
 */
final class SessionNamespaceListener
{
    public const SESSION_KEY = 'engineblock.session_namespace';

    private string $namespace;

    public function __construct(
        private readonly string $sessionCookieName,
        private readonly LoggerInterface $logger,
    ) {
        $this->namespace = $sessionCookieName . '|' . EngineBlock_Saml2_MessageAnnotationDecorator::SERIALIZATION_FORMAT;
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        if (!$request->cookies->has($this->sessionCookieName) || !$request->hasPreviousSession()) {
            return;
        }

        $session = $request->getSession();
        if (!$session->isStarted() && session_status() !== PHP_SESSION_ACTIVE) {
            $session->start();
        }

        $marker = self::readMarker($session);
        if ($marker === $this->namespace || !self::hasData($session)) {
            return;
        }

        $this->logger->notice(
            'Discarding session state that was not written by this release',
            ['session_namespace' => is_string($marker) ? $marker : null, 'expected_namespace' => $this->namespace]
        );
        $session->invalidate();
    }

    /**
     * With native storage the marker is a top-level $_SESSION key, like the Corto flow state: Corto starts the session
     * natively (EngineBlock_Corto_ProxyServer::startSession()), which Symfony's Session::isStarted() does not report.
     * Other storages (e.g. the mock storage in tests) keep it as a session attribute.
     */
    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            if (self::hasNativeData()) {
                $_SESSION[self::SESSION_KEY] = $this->namespace;
            } else {
                unset($_SESSION[self::SESSION_KEY]);
            }
            return;
        }

        $request = $event->getRequest();
        if (!$request->hasSession(true)) {
            return;
        }

        $session = $request->getSession();
        // PHP clears the native session ID on session_destroy(), even if Symfony still reports it as started.
        if (!$session->isStarted() || $session->getId() === '') {
            return;
        }
        if (self::hasSessionData($session)) {
            $session->set(self::SESSION_KEY, $this->namespace);
        } else {
            $session->remove(self::SESSION_KEY);
        }
    }

    private static function readMarker(SessionInterface $session): mixed
    {
        return session_status() === PHP_SESSION_ACTIVE
            ? ($_SESSION[self::SESSION_KEY] ?? null)
            : $session->get(self::SESSION_KEY);
    }

    /**
     * An empty session (such as a fresh one PHP created for an unknown ID) holds no state to discard.
     */
    private static function hasData(SessionInterface $session): bool
    {
        return session_status() === PHP_SESSION_ACTIVE ? self::hasNativeData() : self::hasSessionData($session);
    }

    private static function hasNativeData(): bool
    {
        $data = $_SESSION;
        unset($data[self::SESSION_KEY], $data['_sf2_meta']);
        foreach (['_sf2_attributes', '_symfony_flashes'] as $bag) {
            if (empty($data[$bag])) {
                unset($data[$bag]);
            }
        }
        return $data !== [];
    }

    private static function hasSessionData(SessionInterface $session): bool
    {
        $attributes = $session->all();
        unset($attributes[self::SESSION_KEY]);
        return $attributes !== []
            || ($session instanceof FlashBagAwareSessionInterface && $session->getFlashBag()->peekAll() !== []);
    }
}
