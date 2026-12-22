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

use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Mime\Email;

final class DebugIdpMailTest extends LegacyFlowTestCase
{
    private const DEBUG_URL = 'https://engine.dev.openconext.local/authentication/sp/debug';
    private const IDP_NAME = 'Mail-Debug-IdP';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = $this->createBrowser();
        $this->clearRegisteredEntities();
        $this->registerIdp(self::IDP_NAME);
    }

    #[Test]
    public function opening_the_debug_result_after_a_test_login_sends_no_mail(): void
    {
        $page = $this->loginThroughDebugFlow();

        $this->assertStringContainsString(self::IDP_NAME, $page->html());
        $this->assertCount(0, $this->sentMails);
    }

    #[Test]
    public function requesting_the_mail_sends_exactly_one_mail_with_the_attributes_shown_on_screen(): void
    {
        $this->loginThroughDebugFlow();

        $page = $this->send($this->client, 'POST', self::DEBUG_URL, ['mail' => 'true']);

        $this->assertCount(1, $this->sentMails);
        $mail = $this->sentMails[0];
        $this->assertInstanceOf(Email::class, $mail);

        $configuration = self::getContainer()->getParameter('email_idp_debugging');
        $this->assertSame($configuration['to']['address'], $mail->getTo()[0]->getAddress());
        $this->assertSame($configuration['from']['address'], $mail->getFrom()[0]->getAddress());
        $this->assertSame(sprintf($configuration['subject'], self::IDP_NAME), $mail->getSubject());

        $this->assertSame(1, preg_match('/"urn:mace:dir:attribute-def:uid"\n-+\n.*?\nValues:\n\s*\* (test\d+)\b/s', $mail->getTextBody(), $matches));
        $this->assertStringContainsString('urn:mace:dir:attribute-def:uid', $page->html());
        $this->assertStringContainsString($matches[1], $page->html());

        $this->assertStringContainsString(
            self::getContainer()->get('translator')->trans('attributes_data_mailed'),
            $page->html()
        );
    }

    #[Test]
    public function any_value_of_the_mail_field_sends_the_mail_but_only_true_shows_the_confirmation(): void
    {
        $this->loginThroughDebugFlow();

        $page = $this->send($this->client, 'POST', self::DEBUG_URL, ['mail' => 'false']);

        $this->assertCount(1, $this->sentMails);
        $this->assertStringNotContainsString(
            self::getContainer()->get('translator')->trans('attributes_data_mailed'),
            $page->html()
        );
    }

    #[Test]
    public function clearing_the_result_removes_it_and_sends_no_extra_mail(): void
    {
        $this->loginThroughDebugFlow();
        $this->send($this->client, 'POST', self::DEBUG_URL, ['mail' => 'true']);
        $this->assertCount(1, $this->sentMails);

        $page = $this->send($this->client, 'POST', self::DEBUG_URL, ['clear' => 'true']);

        $this->assertCount(1, $this->sentMails);
        $this->assertStringNotContainsString('urn:mace:dir:attribute-def:uid', $page->html());

        $page = $this->send($this->client, 'GET', self::DEBUG_URL);
        $this->assertStringNotContainsString('urn:mace:dir:attribute-def:uid', $page->html());
        $this->assertCount(1, $this->sentMails);
    }

    private function loginThroughDebugFlow(): Crawler
    {
        $page = $this->send($this->client, 'GET', self::DEBUG_URL);

        for ($hop = 0; $hop < 4; $hop++) {
            $form = $page->selectButton('GO')->count() > 0 ? $page->selectButton('GO') : $page->selectButton('Submit');
            if ($form->count() === 0) {
                return $page;
            }
            $submitted = $form->form();
            $page = $this->send($this->client, $submitted->getMethod(), $submitted->getUri(), $submitted->getPhpValues());
        }

        $this->fail('The debug flow did not end on the debug result page: ' . substr($page->html(), 0, 500));
    }
}
