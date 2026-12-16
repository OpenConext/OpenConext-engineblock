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

use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use OpenConext\EngineBlock\Metadata\Entity\IdentityProvider;
use OpenConext\EngineBlock\Metadata\Entity\ServiceProvider;
use OpenConext\EngineBlock\Metadata\MetadataRepository\InMemoryMetadataRepository;
use OpenConext\EngineBlock\Metadata\MfaEntityCollection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Surfnet\SamlBundle\Signing\KeyPair;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Twig\Environment;

class EngineBlock_Test_Corto_ProxyServerTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private ?RequestStack $requestStack = null;

    protected function tearDown(): void
    {
        $this->requestStack?->pop();
        $this->requestStack = null;
        parent::tearDown();
    }

    public function testFindRequestFromRequestIdReturnsLinkedRequestEvenIfStoredRequestIsOverwritten()
    {
        $repository = $this->authnRequestRepositoryWithSession();
        $spRequestA = $this->factorySpRequest('_reused', 'https://sp-a.example.edu');
        $ebRequest = $this->factorySpRequest('_eb-request', 'https://engine.example.edu');
        $repository->store($spRequestA);
        $repository->store($ebRequest);
        $repository->link($ebRequest, $spRequestA);

        // Simulate a second SP request with the same ID overwriting the stored request in the session.
        $this->requestStack->getSession()->set(
            'SAMLRequest',
            ['_reused' => $this->factorySpRequest('_reused', 'https://sp-b.example.edu')]
        );

        $this->assertSame($spRequestA, $this->factoryProxyServer()->findRequestFromRequestId('_eb-request'));
    }

    public function testFindRequestFromRequestIdThrowsSessionLostForUnknownRequest()
    {
        $this->authnRequestRepositoryWithSession();

        $this->expectException(EngineBlock_Corto_Module_Services_SessionLostException::class);
        $this->expectExceptionMessage('is not known in this session');

        $this->factoryProxyServer()->findRequestFromRequestId('_unknown');
    }

    public function testFindRequestFromRequestIdThrowsSessionLostForLinkWithoutLinkedRequest()
    {
        $this->authnRequestRepositoryWithSession();
        $session = $this->requestStack->getSession();
        $session->set('SAMLRequest', ['_sp' => $this->factorySpRequest('_sp', 'https://sp-a.example.edu')]);
        $session->set('SAMLRequestLinks', ['_eb-request' => '_sp']);

        $this->expectException(EngineBlock_Corto_Module_Services_SessionLostException::class);
        $this->expectExceptionMessage('Linked request snapshot missing');

        $this->factoryProxyServer()->findRequestFromRequestId('_eb-request');
    }

    private function authnRequestRepositoryWithSession(): EngineBlock_Saml2_AuthnRequestSessionRepository
    {
        $diContainer = EngineBlock_ApplicationSingleton::getInstance()->getDiContainer();
        $symfonyContainer = (fn () => $this->getSymfonyContainer())->call($diContainer);

        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        $this->requestStack = $symfonyContainer->get('request_stack');
        $this->requestStack->push($request);

        return $diContainer->getAuthnRequestSessionRepository();
    }

    private function factorySpRequest(string $id, string $issuer): EngineBlock_Saml2_AuthnRequestAnnotationDecorator
    {
        return EngineBlock_Test_Saml2_MessageFixtures::annotatedAuthnRequest(['id' => $id, 'issuer' => $issuer]);
    }

    public function testDefaultNameIDPolicy()
    {
        $proxyServer = $this->factoryProxyServer();

        $originalRequest = $this->factoryOriginalRequest();
        $identityProvider = $proxyServer->getRepository()->fetchIdentityProviderByEntityId('testIdp');
        $enhancedRequest = EngineBlock_Saml2_AuthnRequestFactory::createFromRequest(
            $originalRequest,
            $identityProvider,
            $proxyServer
        );

        $nameIdPolicy = $enhancedRequest->getNameIdPolicy();
        $this->assertSame(['AllowCreate' => true], $nameIdPolicy);
    }

    public function testAllowCreateIsSet()
    {
        $proxyServer = $this->factoryProxyServer();

        $originalRequest = $this->factoryOriginalRequest();
        $identityProvider = $proxyServer->getRepository()->fetchIdentityProviderByEntityId('testIdp');
        $enhancedRequest = EngineBlock_Saml2_AuthnRequestFactory::createFromRequest(
            $originalRequest,
            $identityProvider,
            $proxyServer
        );

        $nameIdPolicy = $enhancedRequest->getNameIdPolicy();

        $this->assertContains(
            'AllowCreate',
            array_keys($nameIdPolicy),
            'The NameIDPolicy should contain the key "AllowCreate"',
        );
    }

    public function testNameIDFormatIsSetFromRemoteMetaData()
    {
        $proxyServer = $this->factoryProxyServer();
        $originalRequest = $this->factoryOriginalRequest();

        $identityProvider = $proxyServer->getRepository()->fetchIdentityProviderByEntityId('testIdp');
        $identityProvider->nameIdFormat = 'urn:example:nameid-format:foo';

        $enhancedRequest = EngineBlock_Saml2_AuthnRequestFactory::createFromRequest(
            $originalRequest,
            $identityProvider,
            $proxyServer
        );

        $nameIdPolicy = $enhancedRequest->getNameIdPolicy();
        $this->assertEquals($nameIdPolicy['Format'], 'urn:example:nameid-format:foo');
        $this->assertTrue($nameIdPolicy['AllowCreate']);
    }

    public function testAllowCreateIsOmittedForTransientNameIDFormat()
    {
        $proxyServer = $this->factoryProxyServer();
        $originalRequest = $this->factoryOriginalRequest();

        $identityProvider = $proxyServer->getRepository()->fetchIdentityProviderByEntityId('testIdp');
        $identityProvider->nameIdFormat = \SimpleSAML\SAML2\Constants::NAMEID_TRANSIENT;

        $enhancedRequest = EngineBlock_Saml2_AuthnRequestFactory::createFromRequest(
            $originalRequest,
            $identityProvider,
            $proxyServer
        );

        $this->assertSame(
            ['Format' => \SimpleSAML\SAML2\Constants::NAMEID_TRANSIENT],
            $enhancedRequest->getNameIdPolicy()
        );
    }

    #[DataProvider('invalidAuthnContextConfigurationProvider')]
    public function testInvalidConfiguredAuthnContextIsAConfigurationError(
        ?string $defaultAuthnContext,
        ?string $mfaMethod
    ): void {
        $spEntityId = 'https://sp.example.org/metadata';
        $idp = new IdentityProvider(
            'https://idp.example.org/metadata',
            mfaEntities: $mfaMethod === null
                ? null
                : MfaEntityCollection::fromMetadataPush([['name' => $spEntityId, 'level' => $mfaMethod]]),
            defaultRAC: $defaultAuthnContext,
        );
        $proxyServer = $this->factoryProxyServer();
        $proxyServer->setLogger(new NullLogger());
        $proxyServer->setRepository(new InMemoryMetadataRepository([$idp], [new ServiceProvider($spEntityId)]));
        $request = EngineBlock_Test_Saml2_MessageFixtures::annotatedAuthnRequest(['issuer' => $spEntityId]);

        $this->expectException(EngineBlock_Corto_ProxyServer_Exception::class);
        $this->expectExceptionMessage('expected an absolute URI');

        $proxyServer->sendAuthenticationRequest($request, $idp->entityId);
    }

    public static function invalidAuthnContextConfigurationProvider(): array
    {
        return [
            'default authentication context' => ['invalid-default-context', null],
            'MFA method' => [null, 'invalid-mfa-method'],
        ];
    }

    #[DataProvider('provideKeyExpectations')]
    public function testGetSigningCertificates(?string $keyOverride, bool $force, string $expectedResult)
    {
        $keys = [
            'default' => $this->buildKeyPair('default', 'default'),
            'rollover' => $this->buildKeyPair('rollover', 'rollover'),
        ];
        $proxyServer = $this->factoryProxyServer();
        $proxyServer->setKeyPairs($keys);

        if ($keyOverride) {
            $proxyServer->setKeyId($keyOverride);
        }

        $keyPair = $proxyServer->getSigningCertificates($force);
        $this->assertEquals($keyPair->getPrivateKey(), $keys[$expectedResult]->getPrivateKey());
        $this->assertEquals($keyPair->getCertificate(), $keys[$expectedResult]->getCertificate());
    }

    private function buildKeyPair(string $key, string $cert): EngineBlock_X509_KeyPair
    {
        return new EngineBlock_X509_KeyPair(
            new EngineBlock_X509_Certificate(openssl_x509_read(file_get_contents(__DIR__."/fixture/{$key}.pem.crt"))),
            new EngineBlock_X509_PrivateKey(__DIR__."/fixture/{$cert}.pem.key")
        );
    }

    public static function provideKeyExpectations()
    {
        return [
            'force default signing key' => [null, true, 'default'],
            'require specific key is overridden by forcing the default' => ['rollover', true, 'default'],
            'require specific key' => ['rollover', false, 'rollover'],
            'requiring nothing yield the default' => [null, false, 'default'],
        ];
    }

    private function factoryOriginalRequest(): EngineBlock_Saml2_AuthnRequestAnnotationDecorator
    {
        return EngineBlock_Test_Saml2_MessageFixtures::annotatedAuthnRequest();
    }

    private function factoryProxyServer()
    {
        $twig = Mockery::mock(Environment::class);
        $proxyServer = new EngineBlock_Corto_ProxyServer($twig);

        $proxyServer->setRepository(new InMemoryMetadataRepository(
            array(new IdentityProvider('testIdp')),
            array()
        ));

        return $proxyServer;
    }
}
