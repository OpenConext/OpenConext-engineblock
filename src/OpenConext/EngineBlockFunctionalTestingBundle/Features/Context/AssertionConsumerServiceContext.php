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

namespace OpenConext\EngineBlockFunctionalTestingBundle\Features\Context;

use Behat\Behat\Context\Context;
use Behat\Gherkin\Node\TableNode;
use OpenConext\EngineBlockFunctionalTestingBundle\Features\Support\ReadsSamlResponseFromMink;
use OpenConext\EngineBlockFunctionalTestingBundle\Fixtures\ServiceRegistryFixture;
use OpenConext\EngineBlockFunctionalTestingBundle\Mock\EntityRegistry;
use OpenConext\EngineBlockFunctionalTestingBundle\Mock\MockServiceProvider;
use RuntimeException;
use SAML2\Constants;

class AssertionConsumerServiceContext implements Context
{
    use ReadsSamlResponseFromMink;

    private const BINDINGS = [
        'HTTP-POST' => Constants::BINDING_HTTP_POST,
        'HTTP-Redirect' => Constants::BINDING_HTTP_REDIRECT,
        'HTTP-Artifact' => Constants::BINDING_HTTP_ARTIFACT,
    ];

    private const RESPONSE = '/samlp:Response';

    public function __construct(
        private readonly ServiceRegistryFixture $serviceRegistryFixture,
        private readonly EntityRegistry $mockSpRegistry,
        private readonly EntityRegistry $mockIdpRegistry,
    ) {
    }

    /**
     * @Given SP :spName has the following ACS endpoints:
     */
    public function spHasTheFollowingAcsEndpoints(string $spName, TableNode $table): void
    {
        $endpoints = [];

        foreach ($table->getColumnsHash() as $row) {
            $binding = self::BINDINGS[$row['binding']] ?? throw new RuntimeException(sprintf(
                'Unknown binding "%s", use one of: %s.',
                $row['binding'],
                implode(', ', array_keys(self::BINDINGS)),
            ));

            $endpoints[] = [
                'index' => (int) $row['index'],
                'binding' => $binding,
                'location' => $this->acsLocation($spName, $row['endpoint']),
            ];
        }

        $this->serviceRegistryFixture
            ->setSpAssertionConsumerServices($this->mockSp($spName)->entityId(), $endpoints)
            ->save();
    }

    /**
     * @Given SP :spName requests ACS index :index
     */
    public function spRequestsAcsIndex(string $spName, string $index): void
    {
        $this->mockSp($spName)->setRequestedAssertionConsumerServiceIndex((int) $index);
        $this->mockSpRegistry->save();
    }

    /**
     * @Given SP :spName requests the ACS URL of endpoint :endpoint
     */
    public function spRequestsTheAcsUrlOfEndpoint(string $spName, string $endpoint): void
    {
        $this->mockSp($spName)->setRequestedAssertionConsumerServiceUrl($this->acsLocation($spName, $endpoint));
        $this->mockSpRegistry->save();
    }

    /**
     * @Given SP :spName sends its AuthnRequest transparently via IdP :idpName
     */
    public function spSendsItsAuthnRequestTransparentlyViaIdp(string $spName, string $idpName): void
    {
        $this->mockSp($spName)->useIdpTransparently($this->mockIdpRegistry->get($idpName)->entityId());
        $this->mockSpRegistry->save();
    }

    /**
     * @Given SP :spName is a transparent issuer
     */
    public function spIsATransparentIssuer(string $spName): void
    {
        $this->serviceRegistryFixture->setSpEntityTransparentIssuer($this->mockSp($spName)->entityId())->save();
    }

    /**
     * @Then the SAML response for SP :spName should be delivered to ACS endpoint :endpoint
     */
    public function theSamlResponseShouldBeDeliveredToAcsEndpoint(string $spName, string $endpoint): void
    {
        $expected = $this->acsLocation($spName, $endpoint);
        $destination = $this->response()->requiredValue(self::RESPONSE . '/@Destination');
        $delivered = $this->minkContext->getSession()->getCurrentUrl();

        if ($destination !== $expected || $delivered !== $expected) {
            throw new RuntimeException(sprintf(
                'Expected delivery to "%s", Destination is "%s", the browser was sent to "%s".',
                $expected,
                $destination,
                $delivered,
            ));
        }
    }

    private function acsLocation(string $spName, string $endpoint): string
    {
        return $this->mockSp($spName)->assertionConsumerServiceLocation() . '?endpoint=' . $endpoint;
    }

    private function mockSp(string $spName): MockServiceProvider
    {
        return $this->mockSpRegistry->get($spName);
    }
}
