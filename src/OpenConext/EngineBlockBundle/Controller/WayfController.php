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

namespace OpenConext\EngineBlockBundle\Controller;

use EngineBlock_ApplicationSingleton;
use EngineBlock_Corto_Adapter;
use EngineBlock_Exception;
use OpenConext\EngineBlock\Service\SsoSessionService;
use OpenConext\EngineBlock\Service\Wayf\RememberedIdpCookie;
use OpenConext\EngineBlockBridge\ResponseFactory;
use OpenConext\EngineBlockBundle\Service\DiscoverySelectionService;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;

class WayfController
{
    /**
     * @var EngineBlock_ApplicationSingleton
     */
    private $engineBlockApplicationSingleton;
    /**
     * @var Environment
     */
    private $twig;
    /**
     * @var SsoSessionService
     */
    private $sessionService;
    /**
     * @var DiscoverySelectionService
     */
    private $discoverySelectionService;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @param EngineBlock_ApplicationSingleton $engineBlockApplicationSingleton
     * @param Environment $twig
     * @param SsoSessionService $sessionService
     */
    public function __construct(
        EngineBlock_ApplicationSingleton $engineBlockApplicationSingleton,
        Environment $twig,
        SsoSessionService $sessionService,
        DiscoverySelectionService $discoverySelectionService,
        LoggerInterface $logger
    ) {
        $this->engineBlockApplicationSingleton = $engineBlockApplicationSingleton;
        $this->twig = $twig;
        $this->sessionService = $sessionService;
        $this->discoverySelectionService = $discoverySelectionService;
        $this->logger = $logger;
    }

    #[Route(path: '/authentication/idp/process-wayf', name: 'authentication_wayf_process_wayf', methods: ['GET', 'POST'])]
    public function processWayfAction(Request $request)
    {
        $proxyServer = new EngineBlock_Corto_Adapter();
        $proxyServer->processWayf();

        $response = ResponseFactory::fromEngineBlockResponse($this->engineBlockApplicationSingleton->getHttpResponse());

        $session = $request->getSession();
        if ($session === null) {
            throw new EngineBlock_Exception('Could not set discovery override, no session available!');
        }

        if ($request->request->get(DiscoverySelectionService::USED_DISCOVERY_HASH_PARAM, '') !== '') {
            $this->discoverySelectionService->registerDiscoveryHash(
                $session,
                $request->request->get(DiscoverySelectionService::USED_DISCOVERY_HASH_PARAM)
            );
        } else {
            $this->discoverySelectionService->clearDiscoveryHash($session);
        }

        return $response;
    }

    #[Route(path: '/authentication/idp/help-discover', name: 'authentication_wayf_help_discover', methods: ['GET'])]
    public function helpDiscoverAction()
    {
        return new Response($this->twig->render('@theme/Authentication/View/IdentityProvider/help-discover.html.twig'));
    }

    private function isRememberChoiceEnabled(): bool
    {
        return $this->engineBlockApplicationSingleton->getDiContainer()->getRememberChoice() === true
            || $this->engineBlockApplicationSingleton->getDiContainerRuntime()->rememberChoicePerIdp;
    }

    private function clearRememberedIdpCookie(string $cookie): void
    {
        if ($cookie === RememberedIdpCookie::NAME) {
            $this->engineBlockApplicationSingleton->getDiContainerRuntime()->rememberedIdpCookie->clear();
        }
    }

    private function getCookies(): array
    {
        $cookies = [
            $this->engineBlockApplicationSingleton->getDiContainer()->getSessionCookieName(),
            'rememberchoice',
            RememberedIdpCookie::NAME,
            'lang',
            'selectedidps',
        ];

        if ($this->engineBlockApplicationSingleton->getDiContainer()->getFeatureConfiguration()
            ->hasFeature("eb.enable_sso_session_cookie")) {
            $cookies[] = SsoSessionService::SSO_SESSION_COOKIE_NAME;
        }

        return $cookies;
    }

    #[Route(path: '/authentication/idp/remove-cookies', name: 'authentication_wayf_remove_cookie', methods: ['GET', 'POST'])]
    public function cookieAction(Request $request)
    {
        if ($this->isRememberChoiceEnabled()) {
            $postData = $request->request->all();
            $cookiesSet = $request->cookies->all();
            $cookies = $this->getCookies();
            $response = new Response();
            $removal = false;
            $all = false;
            if (array_key_exists('remove_all', $postData)) {
                foreach ($cookies as $cookie) {
                    if (array_key_exists((string) $cookie, $cookiesSet)) {
                        unset($cookiesSet[$cookie]);
                        $response->headers->clearCookie($cookie);
                        $this->clearRememberedIdpCookie($cookie);
                    }
                }
                $this->clearServerSession($request);
                $removal = true;
                $all = true;
            } else {
                if (!empty($postData)) {
                    foreach ($cookies as $cookie) {
                        if (array_key_exists('remove_'.$cookie, $postData)) {
                            unset($cookiesSet[$cookie]);
                            $response->headers->clearCookie($cookie);
                            $this->clearRememberedIdpCookie($cookie);
                            if ($cookie === SsoSessionService::SSO_SESSION_COOKIE_NAME) {
                                $this->sessionService->clearSsoSessionCookie();
                            }
                            $removal = true;
                            break;
                        }
                    }
                }
            }

            return $response->setContent(
                $this->twig->render(
                    '@theme/Authentication/View/IdentityProvider/remove-cookies.html.twig',
                    [
                        'removal' => $removal,
                        'all' => $all,
                        'cookies' => $cookies,
                        'cookiesSet' => $cookiesSet,
                    ]
                )
            );
        }

        return new Response($this->twig->render('@theme/Default/View/Error/not-found.html.twig'), 404);
    }

    /**
     * Clear all session data on the server.
     */
    private function clearServerSession(Request $request): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_unset();
            session_destroy();
            // Close Symfony's session storage before the response listener manages cookies.
            if ($request->hasSession() && $request->getSession()->isStarted()) {
                $request->getSession()->save();
            }
            return;
        }

        if ($request->hasPreviousSession()) {
            $session = $request->getSession();
            $session->invalidate();
            $session->save();
        }
    }
}
