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

use OpenConext\EngineBlock\Metadata\Discovery;
use OpenConext\EngineBlockBundle\Tests\FunctionalWebTestCase;
use OpenConext\EngineBlockFunctionalTestingBundle\Features\Support\LogRecordReader;
use OpenConext\EngineBlockFunctionalTestingBundle\Fixtures\ServiceRegistryFixture;
use OpenConext\EngineBlockFunctionalTestingBundle\Mock\EntityRegistry;
use OpenConext\EngineBlockFunctionalTestingBundle\Mock\MockIdentityProvider;
use OpenConext\EngineBlockFunctionalTestingBundle\Mock\MockServiceProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Mime\RawMessage;

/**
 * Runs real EngineBlock flows in-process against the functional-testing mock entities (APP_ENV=ci).
 *
 * The legacy SAML code reads $_GET, $_POST, $_COOKIE and $_SERVER and keeps its HTTP request and
 * response in a singleton. Production gets a fresh PHP process per request; send() recreates that.
 * Every client has its own cookie jar, so several browsers can be simulated side by side.
 */
abstract class LegacyFlowTestCase extends FunctionalWebTestCase
{
    protected const ENGINE_HOST = 'https://engine.dev.openconext.local';
    private const LOG_FILE = '/tmp/eb-fixtures/log-records.ndjson';

    /** @var list<RawMessage> collected per request, as the kernel resets the message logger on every request */
    protected array $sentMails = [];

    protected ServiceRegistryFixture $fixture;

    private mixed $originalLegacyContainer = null;
    private bool $legacyContainerReplaced = false;

    protected function tearDown(): void
    {
        if ($this->legacyContainerReplaced) {
            $application = \EngineBlock_ApplicationSingleton::getInstance();
            (new \ReflectionProperty($application, '_diContainer'))->setValue($application, $this->originalLegacyContainer);
            $this->legacyContainerReplaced = false;
        }

        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->startNewPhpSession();
        $this->sentMails = [];
        if (!is_dir(dirname(self::LOG_FILE))) {
            mkdir(dirname(self::LOG_FILE), 0777, true);
        }
        file_put_contents(self::LOG_FILE, '');
    }

    protected function startNewPhpSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        session_id('');
        $_SESSION = [];
    }

    /** @return array<int, array<string, mixed>> */
    protected function loginGrantedRecords(): array
    {
        return (new LogRecordReader(self::LOG_FILE))->loginGrantedRecords();
    }

    protected function createBrowser(): KernelBrowser
    {
        $client = self::$booted ? new KernelBrowser(self::$kernel) : self::createClient();
        $client->disableReboot();
        $client->followRedirects(false);

        $fixture = self::getContainer()->get('engineblock.functional_testing.fixture.service_registry');
        $this->assertInstanceOf(ServiceRegistryFixture::class, $fixture);
        $this->fixture = $fixture;
        $this->useTheLegacyContainerOfTheBehatSuite();

        return $client;
    }

    /**
     * On the CLI the application picks the phpunit container, which mocks the filter chain and the database.
     * The Behat suite runs behind a web server and gets the functional-testing container; so do these tests.
     */
    private function useTheLegacyContainerOfTheBehatSuite(): void
    {
        $application = \EngineBlock_ApplicationSingleton::getInstance();
        $property = new \ReflectionProperty($application, '_diContainer');
        if ($property->getValue($application) instanceof \EngineBlock_Application_FunctionalTestDiContainer) {
            return;
        }
        $this->originalLegacyContainer = $property->getValue($application);
        $this->legacyContainerReplaced = true;
        $property->setValue($application, new \EngineBlock_Application_FunctionalTestDiContainer(self::$kernel->getContainer()));
    }

    protected function registerIdp(string $name): MockIdentityProvider
    {
        $registry = self::getContainer()->get('engineblock.mock_entities.idp_registry');
        $this->assertInstanceOf(EntityRegistry::class, $registry);
        $idp = self::getContainer()->get('engineblock.mock_entities.idp_factory')->createNew($name);
        $registry->set($name, $idp);
        $registry->save();
        $this->fixture
            ->registerIdp($name, $idp->entityId(), $idp->singleSignOnLocation(), $idp->publicKeyCertData(), [Discovery::create(['en' => $name], [], null)])
            ->save();

        return $registry->get($name);
    }

    protected function registerSp(string $name): MockServiceProvider
    {
        $registry = self::getContainer()->get('engineblock.mock_entities.sp_registry');
        $this->assertInstanceOf(EntityRegistry::class, $registry);
        $sp = self::getContainer()->get('engineblock.mock_entities.sp_factory')->createNew($name);
        $registry->set($name, $sp);
        $registry->save();
        $this->fixture
            ->registerSp($name, $sp->entityId(), $sp->assertionConsumerServiceLocation(), $sp->publicKeyCertData())
            ->save();

        return $registry->get($name);
    }

    protected function clearRegisteredEntities(): void
    {
        $this->fixture->reset();
        foreach (['engineblock.mock_entities.idp_registry', 'engineblock.mock_entities.sp_registry'] as $id) {
            $registry = self::getContainer()->get($id);
            $registry->clear();
            $registry->save();
        }
    }

    protected function send(
        KernelBrowser $client,
        string $method,
        string $uri,
        array $parameters = [],
        int $redirects = 0
    ): Crawler {
        $this->assertLessThan(5, $redirects, 'Too many redirects, last: ' . $uri);

        if (!str_starts_with($uri, 'http')) {
            $uri = self::ENGINE_HOST . $uri;
        }
        $url = parse_url($uri);
        $previous = [$_GET, $_POST, $_COOKIE, $_SERVER];
        $_GET = [];
        $_POST = $method === 'POST' ? $parameters : [];
        $_COOKIE = $client->getCookieJar()->allValues($uri);
        if (session_id() !== '') {
            $_COOKIE[session_name()] = session_id();
        }
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = $url['path'] . (isset($url['query']) ? '?' . $url['query'] : '');
        $_SERVER['QUERY_STRING'] = $url['query'] ?? '';
        $_SERVER['HTTP_HOST'] = $url['host'];
        $_SERVER['HTTPS'] = 'on';
        parse_str($url['query'] ?? '', $_GET);

        try {
            $this->resetLegacyHttpState();
            $page = $client->request($method, $uri, $_POST);
            array_push($this->sentMails, ...$this->getMailerMessages());
        } finally {
            [$_GET, $_POST, $_COOKIE, $_SERVER] = $previous;
        }

        $response = $client->getResponse();

        return $response->isRedirect() && $response->headers->has('Location')
            ? $this->send($client, 'GET', $response->headers->get('Location'), [], $redirects + 1)
            : $page;
    }

    private function resetLegacyHttpState(): void
    {
        $application = \EngineBlock_ApplicationSingleton::getInstance();
        $bootstrapper = (new \ReflectionProperty($application, '_bootstrapper'))->getValue($application);
        (new \ReflectionMethod($bootstrapper, '_bootstrapHttpCommunication'))->invoke($bootstrapper);
    }
}
