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

use OpenConext\EngineBlockBundle\Pdp\Dto\Request;
use OpenConext\EngineBlockBundle\Pdp\PolicyDecision;
use OpenConext\EngineBlockFunctionalTestingBundle\Fixtures\DataStore\AbstractDataStore;
use OpenConext\EngineBlockFunctionalTestingBundle\Mock\MockIdentityProvider;
use OpenConext\EngineBlockFunctionalTestingBundle\Mock\MockServiceProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * What EngineBlock asks the PDP, and about which SP, with the real filter chain and the PDP test double.
 *
 * Assumptions of the ci fixture that these tests do NOT prove for production:
 * - the PDP client ID is the hardcoded "Federation" of FunctionalTestDiContainer, not the pdp.client_id parameter
 * - the user is provisioned by FakeUserDirectory, so the subject ID is the fake "urn:collab:person:*" value
 * - the aggregated attribute comes from FunctionalTestingAttributeAggregationClient, not from a real aggregator
 */
final class PdpRequestTest extends LegacyFlowTestCase
{
    private const ORCID = 'urn:mace:dir:attribute-def:eduPersonOrcid';
    private const UID = 'urn:mace:dir:attribute-def:uid';
    private const IDP_USER_UID = 'pdp-test-user';

    private MockIdentityProvider $idp;
    private KernelBrowser $client;

    protected static function getKernelClass(): string
    {
        return RecordingPdpKernel::class;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = $this->createBrowser();
        $this->clearRegisteredEntities();
        $this->idp = $this->registerIdp('Pdp-IdP');
        $this->idp->setAttribute(self::UID, [self::IDP_USER_UID]);
        self::getContainer()->get('engineblock.mock_entities.idp_registry')->save();
        $this->store('engineblock.function_testing.data_store.pdp_client')->save(PolicyDecision::DECISION_PERMIT);
        $this->store('engineblock.function_testing.data_store.attribute_aggregation_client')->save([
            ['name' => self::ORCID, 'values' => ['0000-0002-1825-0097'], 'source' => 'voot'],
        ]);
    }

    protected function tearDown(): void
    {
        $this->store('engineblock.function_testing.data_store.pdp_client')->save(null);
        $this->store('engineblock.function_testing.data_store.attribute_aggregation_client')->save([]);

        parent::tearDown();
    }

    #[Test]
    public function a_direct_sp_is_the_resource_of_the_decision_request(): void
    {
        $sp = $this->registerSp('Direct-SP');
        $this->requirePdpAndAggregationFor($sp);

        $page = $this->loginAt($sp);
        $this->assertConsentIsShown($page);

        $request = $this->theOnlyRequest();
        $this->assertSame([$sp->entityId()], $this->resource($request, 'SPentityID'));
        $this->assertSame([$this->idp->entityId()], $this->resource($request, 'IDPentityID'));
        $this->assertSame(['Federation'], $this->resource($request, 'ClientID'));
        $this->assertSame(['0000-0002-1825-0097'], $this->subject($request, self::ORCID));
        $this->assertProvisionedSubject($request);
    }

    #[Test]
    public function behind_a_trusted_proxy_the_end_sp_and_not_the_proxy_is_judged(): void
    {
        $this->registerSp('Proxy-SP');
        $endSp = $this->registerSp('End-SP');
        $proxy = $this->registerTrustedProxy('Proxy-SP', $endSp);
        $this->requirePdpAndAggregationFor($endSp);

        $page = $this->loginAt($proxy);
        $this->assertConsentIsShown($page);

        $request = $this->theOnlyRequest();
        $this->assertSame([$endSp->entityId()], $this->resource($request, 'SPentityID'));
        $this->assertSame([$this->idp->entityId()], $this->resource($request, 'IDPentityID'));
        $this->assertSame(['Federation'], $this->resource($request, 'ClientID'));
        $this->assertSame(['0000-0002-1825-0097'], $this->subject($request, self::ORCID));
        $this->assertProvisionedSubject($request);
    }

    #[Test]
    public function the_pdp_requirement_of_the_proxy_does_not_apply_when_the_end_sp_needs_no_decision(): void
    {
        $this->registerSp('Proxy-SP');
        $this->registerSp('End-SP');
        $proxy = $this->registerTrustedProxy('Proxy-SP', $this->spNamed('End-SP'));
        $this->fixture->requiresPolicyEnforcementDecisionForSp($proxy->entityId())->save();

        $page = $this->loginAt($proxy);

        $this->assertConsentIsShown($page);
        $this->assertSame([], $this->requests());
    }

    private function assertConsentIsShown(Crawler $page): void
    {
        $this->assertCount(1, $page->filter('.consent__content'), 'The login did not get through to the consent screen');
    }

    private function requirePdpAndAggregationFor(MockServiceProvider $sp): void
    {
        $this->fixture
            ->requiresPolicyEnforcementDecisionForSp($sp->entityId())
            ->requireAttributeAggregationForSp($sp->entityId())
            ->allowAttributeValueForSp($sp->entityId(), self::ORCID, '*', 'voot')
            ->save();
    }

    private function loginAt(MockServiceProvider $sp): Crawler
    {
        $page = $this->send($this->client, 'GET', $sp->loginUrlRedirect());
        $toIdp = $page->filter('form')->form();
        $page = $this->send($this->client, 'POST', $toIdp->getUri(), $toIdp->getPhpValues());
        $toEngine = $page->selectButton('GO')->form();

        return $this->send($this->client, 'POST', $toEngine->getUri(), $toEngine->getPhpValues());
    }

    private function spNamed(string $name): MockServiceProvider
    {
        return self::getContainer()->get('engineblock.mock_entities.sp_registry')->get($name);
    }

    private function registerTrustedProxy(string $proxyName, MockServiceProvider $endSp): MockServiceProvider
    {
        $proxy = $this->spNamed($proxyName);
        $proxy->signAuthnRequests();
        $proxy->getAuthnRequest()->setRequesterID([$endSp->entityId()]);
        self::getContainer()->get('engineblock.mock_entities.sp_registry')->save();
        $this->fixture
            ->setSpEntityWantsSignature($proxy->entityId())
            ->setSpEntityTrustedProxy($proxy->entityId())
            ->save();

        return $proxy;
    }

    private function theOnlyRequest(): Request
    {
        $this->assertCount(1, $this->requests(), 'Exactly one PDP call is expected per login');

        return $this->requests()[0];
    }

    private function assertProvisionedSubject(Request $request): void
    {
        $this->assertSame([self::IDP_USER_UID], $this->subject($request, self::UID));
        $this->assertSame(
            ['urn:collab:person:engine-test-stand.openconext.org:' . self::IDP_USER_UID],
            $this->subject($request, 'urn:oasis:names:tc:SAML:1.1:nameid-format:unspecified')
        );
    }

    /** @return list<string> */
    private function resource(Request $request, string $id): array
    {
        return $this->valuesOf($request->resource->attributes, $id);
    }

    /** @return list<string> */
    private function subject(Request $request, string $id): array
    {
        return $this->valuesOf($request->accessSubject->attributes, $id);
    }

    /** @return list<string> */
    private function valuesOf(array $attributes, string $id): array
    {
        return array_values(array_map(
            fn ($attribute) => $attribute->value,
            array_filter($attributes, fn ($attribute) => $attribute->attributeId === $id)
        ));
    }

    /** @return list<Request> */
    private function requests(): array
    {
        return self::getContainer()->get(RecordingPdpClient::class)->requests;
    }

    private function store(string $id): AbstractDataStore
    {
        return self::getContainer()->get($id);
    }
}
