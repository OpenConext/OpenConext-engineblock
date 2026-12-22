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
use OpenConext\EngineBlockFunctionalTestingBundle\Features\Support\ReadsSamlResponseFromMink;
use OpenConext\EngineBlockFunctionalTestingBundle\Mock\EntityRegistry;
use RuntimeException;

class SamlResponseContext implements Context
{
    use ReadsSamlResponseFromMink;

    private const RESPONSE = '/samlp:Response';
    private const ASSERTION = '/samlp:Response/saml:Assertion';
    private const CONFIRMATION = self::ASSERTION . '/saml:Subject/saml:SubjectConfirmation/saml:SubjectConfirmationData';
    private const CONDITIONS = self::ASSERTION . '/saml:Conditions';

    public function __construct(
        private readonly EntityRegistry $mockSpRegistry,
        private readonly EntityRegistry $mockIdpRegistry,
    ) {
    }

    /**
     * @Then the SAML response should be a regular response to the AuthnRequest of SP :spName
     */
    public function theSamlResponseShouldBeARegularResponseToTheAuthnRequestOfSp(string $spName): void
    {
        $sp = $this->mockSpRegistry->get($spName);
        $response = $this->response();
        $requestId = $sp->getAuthnRequest()->getId();
        $destination = $response->requiredValue(self::RESPONSE . '/@Destination');

        $this->assertSame($sp->assertionConsumerServiceLocation(), $destination, 'Response Destination');
        $this->assertSame($requestId, $response->requiredValue(self::RESPONSE . '/@InResponseTo'), 'Response InResponseTo');
        $this->assertSame($requestId, $response->requiredValue(self::CONFIRMATION . '/@InResponseTo'), 'SubjectConfirmationData InResponseTo');
        $this->assertSame($destination, $response->requiredValue(self::CONFIRMATION . '/@Recipient'), 'SubjectConfirmationData Recipient');
        $this->assertSame(1, $response->count(self::CONDITIONS . '/saml:AudienceRestriction/saml:Audience'), 'Number of Audience elements');
        $this->assertSame($sp->entityId(), $response->requiredValue(self::CONDITIONS . '/saml:AudienceRestriction/saml:Audience'), 'Audience');
        $this->assertSame(
            $response->requiredValue(self::CONDITIONS . '/@NotOnOrAfter'),
            $response->requiredValue(self::CONFIRMATION . '/@NotOnOrAfter'),
            'SubjectConfirmationData NotOnOrAfter equals Conditions NotOnOrAfter',
        );
    }

    /**
     * @Then the assertion should be valid from now for at most five minutes
     */
    public function theAssertionShouldBeValidFromNowForAtMostFiveMinutes(): void
    {
        $response = $this->response();
        $now = time();
        $notBefore = strtotime($response->requiredValue(self::CONDITIONS . '/@NotBefore'));
        $notOnOrAfter = strtotime($response->requiredValue(self::CONDITIONS . '/@NotOnOrAfter'));

        if ($notBefore > $now || $notBefore < $now - 60) {
            throw new RuntimeException(sprintf('NotBefore %s is not within the last 60 seconds.', date('c', $notBefore)));
        }

        if ($notOnOrAfter <= $now || $notOnOrAfter > $now + 300) {
            throw new RuntimeException(sprintf('NotOnOrAfter %s is not within the next five minutes.', date('c', $notOnOrAfter)));
        }
    }

    /**
     * @Then the NameID of the SAML response should be :expected
     */
    public function theNameIdOfTheSamlResponseShouldBe(string $expected): void
    {
        $actual = $this->response()->requiredValue(self::ASSERTION . '/saml:Subject/saml:NameID');

        $this->assertSame($expected, $actual, 'NameID');
    }

    /**
     * @Then the SAML response should not refer to any AuthnRequest
     */
    public function theSamlResponseShouldNotReferToAnyAuthnRequest(): void
    {
        $count = $this->response()->count('//*[@InResponseTo]');

        if ($count !== 0) {
            throw new RuntimeException(sprintf('Expected no InResponseTo anywhere, found %d.', $count));
        }
    }

    /**
     * @Then the SAML response should be issued by IdP :idpName
     */
    public function theSamlResponseShouldBeIssuedByIdp(string $idpName): void
    {
        $entityId = $this->mockIdpRegistry->get($idpName)->entityId();

        $this->assertSame($entityId, $this->response()->requiredValue(self::RESPONSE . '/saml:Issuer'), 'Response issuer');
        $this->assertSame($entityId, $this->response()->requiredValue(self::ASSERTION . '/saml:Issuer'), 'Assertion issuer');
    }

    /**
     * @Then the SAML response should not be issued by IdP :idpName
     */
    public function theSamlResponseShouldNotBeIssuedByIdp(string $idpName): void
    {
        $entityId = $this->mockIdpRegistry->get($idpName)->entityId();

        if ($this->response()->requiredValue(self::RESPONSE . '/saml:Issuer') === $entityId) {
            throw new RuntimeException(sprintf('The response is issued by IdP "%s", it should be issued by EngineBlock.', $idpName));
        }
    }

    /**
     * @Then the assertion should list IdP :idpName as its only authenticating authority
     */
    public function theAssertionShouldListIdpAsItsOnlyAuthenticatingAuthority(string $idpName): void
    {
        $path = self::ASSERTION . '/saml:AuthnStatement/saml:AuthnContext/saml:AuthenticatingAuthority';
        $response = $this->response();

        $this->assertSame(1, $response->count($path), 'Number of AuthenticatingAuthority elements');
        $this->assertSame($this->mockIdpRegistry->get($idpName)->entityId(), $response->requiredValue($path), 'AuthenticatingAuthority');
    }

    private function assertSame(mixed $expected, mixed $actual, string $what): void
    {
        if ($expected !== $actual) {
            throw new RuntimeException(sprintf('%s: expected %s but got %s.', $what, var_export($expected, true), var_export($actual, true)));
        }
    }
}
