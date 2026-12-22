<?php

/**
 * Copyright 2026 SURFnet B.V.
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

declare(strict_types=1);

namespace OpenConext\EngineBlockBundle\Ci;

use OpenConext\EngineBlockFunctionalTestingBundle\Mock\MockIdentityProvider;
use OpenConext\EngineBlockFunctionalTestingBundle\Mock\MockServiceProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The WAYF decisions of the global wayf.remember_choice mode. That mode remembers the choice in the
 * client-side "rememberchoice" cookie (set by the WAYF javascript), as a JSON encoded IdP entity ID.
 */
final class GlobalRememberChoiceTest extends LegacyFlowTestCase
{
    private const WAYF_TEXT = 'Select an account to login to';
    private const NO_PASSIVE = 'urn:oasis:names:tc:SAML:2.0:status:NoPassive';

    private MockIdentityProvider $firstIdp;
    private MockIdentityProvider $secondIdp;
    private MockServiceProvider $sp;

    protected static function getKernelClass(): string
    {
        return GlobalRememberChoiceKernel::class;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->createBrowser();
        $this->clearRegisteredEntities();
        $this->firstIdp = $this->registerIdp('First-IdP');
        $this->secondIdp = $this->registerIdp('Second-IdP');
        $this->sp = $this->registerSp('Global-SP');
    }

    #[Test]
    public function a_valid_remembered_choice_sends_the_login_straight_to_that_idp(): void
    {
        $client = $this->browserRemembering($this->secondIdp);

        $page = $this->send($client, 'GET', $this->sp->loginUrlRedirect());

        $this->assertStringNotContainsString(self::WAYF_TEXT, $page->html());
        $this->assertSendsAuthnRequestTo($page, $this->secondIdp);
    }

    #[Test]
    public function a_remembered_choice_does_not_skip_the_wayf_when_the_sp_forces_authentication(): void
    {
        $this->sp->setAuthnRequestToForceAuthn();
        $this->saveSp();
        $client = $this->browserRemembering($this->secondIdp);

        $page = $this->send($client, 'GET', $this->sp->loginUrlRedirect());

        $this->assertStringContainsString(self::WAYF_TEXT, $page->html());
    }

    #[Test]
    public function a_remembered_idp_that_is_not_a_candidate_for_this_login_shows_the_wayf(): void
    {
        $client = $this->browserRemembering($this->secondIdp);
        $this->fixture->reset();
        $this->registerIdp('First-IdP');
        $this->registerIdp('Third-IdP');
        $this->sp = $this->registerSp('Global-SP');

        $page = $this->send($client, 'GET', $this->sp->loginUrlRedirect());

        $this->assertStringContainsString(self::WAYF_TEXT, $page->html());
    }

    #[Test]
    public function without_a_remembered_choice_the_wayf_is_shown(): void
    {
        $page = $this->send($this->createBrowser(), 'GET', $this->sp->loginUrlRedirect());

        $this->assertStringContainsString(self::WAYF_TEXT, $page->html());
    }

    #[Test]
    public function a_passive_login_without_a_usable_choice_gets_no_passive_and_no_wayf(): void
    {
        $this->sp->setAuthnRequestToPassive();
        $this->saveSp();

        $page = $this->send($this->createBrowser(), 'GET', $this->sp->loginUrlRedirect());

        $this->assertStringNotContainsString(self::WAYF_TEXT, $page->html());
        $this->assertStringContainsString(self::NO_PASSIVE, $this->decodedSamlResponse($page));
    }

    #[Test]
    public function a_choice_remembered_in_one_browser_does_not_apply_to_another_browser(): void
    {
        $browserA = $this->browserRemembering($this->firstIdp);
        $browserB = $this->createBrowser();

        $firstPageA = $this->send($browserA, 'GET', $this->sp->loginUrlRedirect());
        $pageB = $this->send($browserB, 'GET', $this->sp->loginUrlRedirect());
        $secondPageA = $this->send($browserA, 'GET', $this->sp->loginUrlRedirect());

        $this->assertStringNotContainsString(self::WAYF_TEXT, $firstPageA->html());
        $this->assertSendsAuthnRequestTo($firstPageA, $this->firstIdp);
        $this->assertStringContainsString(self::WAYF_TEXT, $pageB->html());
        $this->assertStringNotContainsString(self::WAYF_TEXT, $secondPageA->html());
        $this->assertSendsAuthnRequestTo($secondPageA, $this->firstIdp);
    }

    #[Test]
    public function with_a_single_candidate_the_login_goes_directly_to_that_idp(): void
    {
        $this->fixture->reset();
        $onlyIdp = $this->registerIdp('Only-IdP');
        $this->sp = $this->registerSp('Global-SP');
        $client = $this->createBrowser();

        $page = $this->send($client, 'GET', $this->sp->loginUrlRedirect());

        $this->assertStringNotContainsString(self::WAYF_TEXT, $page->html());
        $this->assertSendsAuthnRequestTo($page, $onlyIdp);
    }

    private function browserRemembering(MockIdentityProvider $idp): KernelBrowser
    {
        $client = $this->createBrowser();
        $client->getCookieJar()->set(new Cookie(
            'rememberchoice',
            json_encode($idp->entityId(), JSON_THROW_ON_ERROR),
            null,
            '/',
            'engine.dev.openconext.local'
        ));

        return $client;
    }

    private function assertSendsAuthnRequestTo(Crawler $page, MockIdentityProvider $idp): void
    {
        $this->assertSame($idp->singleSignOnLocation(), $page->filter('form')->attr('action'));
        $this->assertCount(1, $page->filter('input[name="SAMLRequest"]'));
    }

    private function saveSp(): void
    {
        self::getContainer()->get('engineblock.mock_entities.sp_registry')->save();
    }

    private function decodedSamlResponse(Crawler $page): string
    {
        return (string) base64_decode((string) $page->filter('input[name="SAMLResponse"]')->attr('value'));
    }
}
