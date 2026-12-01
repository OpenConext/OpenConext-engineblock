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
use OpenConext\EngineBlock\Metadata\MetadataRepository\InMemoryMetadataRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use SAML2\Assertion;
use SAML2\AuthnRequest;
use SAML2\Constants;
use SAML2\Response;
use SAML2\XML\saml\Issuer;
use Surfnet\SamlBundle\Signing\KeyPair;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Twig\Environment;

/**
 * Note: this Test only tests setting of NameIDFormat, add other tests if required
 */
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
        $request = new AuthnRequest();
        $request->setId($id);
        $issuerElement = new Issuer();
        $issuerElement->setValue($issuer);
        $request->setIssuer($issuerElement);

        return new EngineBlock_Saml2_AuthnRequestAnnotationDecorator($request);
    }

    public function testCreateTransparentErrorResponseCopiesOnlyTheStatus()
    {
        $status = [
            'Code' => Constants::STATUS_RESPONDER,
            'SubCode' => Constants::STATUS_AUTHN_FAILED,
            'Message' => 'Authentication failed at the IdP',
        ];
        $received = $this->factoryUntrustedResponse($status);

        $response = $this->factoryTransparentErrorProxyServer()->createTransparentErrorResponse(
            $this->factoryOriginalRequest(),
            $received
        );

        // Copied from the received response
        $this->assertSame($status, $response->getStatus());

        // Everything else comes from the base response built for the SP request
        $this->assertSame('_base-response-id', $response->getId());
        $this->assertSame('_sp-request-id', $response->getInResponseTo());
        $this->assertSame('https://engine.example.org/idp', $response->getIssuer()->getValue());
        $this->assertSame('https://sp.example.edu/acs', $response->getDestination());
        $this->assertSame(1000, $response->getIssueInstant());
    }

    public function testCreateTransparentErrorResponseDoesNotCopyUntrustedContent()
    {
        $received = $this->factoryUntrustedResponse([
            'Code' => Constants::STATUS_RESPONDER,
            'SubCode' => Constants::STATUS_AUTHN_FAILED,
            'Message' => 'Failed',
        ]);

        $response = $this->factoryTransparentErrorProxyServer()->createTransparentErrorResponse(
            $this->factoryOriginalRequest(),
            $received
        );

        $this->assertSame([], $response->getAssertions());
        $this->assertNotSame($received->getId(), $response->getId());
        $this->assertNotSame($received->getInResponseTo(), $response->getInResponseTo());
        $this->assertNotSame($received->getIssuer()->getValue(), $response->getIssuer()->getValue());
        $this->assertNotSame($received->getDestination(), $response->getDestination());
        $this->assertNotSame($received->getIssueInstant(), $response->getIssueInstant());
        $this->assertFalse($response->isTransparentErrorResponse());

        $xml = $response->getSspMessage()->toUnsignedXML()->ownerDocument->saveXML();
        $this->assertStringNotContainsString('Assertion', $xml);
        $this->assertStringNotContainsString('loa3', $xml);
    }

    public function testCreateTransparentErrorResponseKeepsStatusWithoutSubCodeAndMessage()
    {
        $received = $this->factoryUntrustedResponse(['Code' => Constants::STATUS_REQUESTER]);

        $response = $this->factoryTransparentErrorProxyServer()->createTransparentErrorResponse(
            $this->factoryOriginalRequest(),
            $received
        );

        // The SAML2 library always reports the three status keys, with null for the missing ones
        $this->assertSame(
            ['Code' => Constants::STATUS_REQUESTER, 'SubCode' => null, 'Message' => null],
            $response->getStatus()
        );
    }

    private function factoryUntrustedResponse(array $status): EngineBlock_Saml2_ResponseAnnotationDecorator
    {
        $issuer = new Issuer();
        $issuer->setValue('https://idp.example.org/metadata');

        $assertion = new Assertion();
        $assertion->setIssuer($issuer);
        $assertion->setAuthnContextClassRef('http://example.org/assurance/loa3');

        $response = new Response();
        $response->setId('_received-response-id');
        $response->setIssueInstant(5000);
        $response->setIssuer($issuer);
        $response->setDestination('https://engine.example.org/authentication/sp/consume-assertion');
        $response->setInResponseTo('_eb-request-id');
        $response->setStatus($status);
        $response->setAssertions([$assertion]);

        return new EngineBlock_Saml2_ResponseAnnotationDecorator($response);
    }

    private function factoryTransparentErrorProxyServer(): EngineBlock_Corto_ProxyServer
    {
        $proxyServer = new class (Mockery::mock(Environment::class)) extends EngineBlock_Corto_ProxyServer {
            protected function _createBaseResponse(EngineBlock_Saml2_AuthnRequestAnnotationDecorator $request)
            {
                $this->_logger = new NullLogger();

                $issuer = new Issuer();
                $issuer->setValue('https://engine.example.org/idp');

                $response = new Response();
                $response->setId('_base-response-id');
                $response->setIssueInstant(1000);
                $response->setInResponseTo('_sp-request-id');
                $response->setDestination('https://sp.example.edu/acs');
                $response->setIssuer($issuer);
                $response->setStatus(['Code' => Constants::STATUS_SUCCESS]);

                return new EngineBlock_Saml2_ResponseAnnotationDecorator($response);
            }
        };

        return $proxyServer;
    }

    public function testDefaultNameIDPolicy()
    {
        $proxyServer = $this->factoryProxyServer();

        $originalRequest = $this->factoryOriginalRequest();
        $identityProvider = $proxyServer->getRepository()->fetchIdentityProviderByEntityId('testIdp');
        /** @var AuthnRequest $enhancedRequest */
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
        /** @var AuthnRequest $enhancedRequest */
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
        $identityProvider->nameIdFormat = 'fooFormat';

        /** @var AuthnRequest $enhancedRequest */
        $enhancedRequest = EngineBlock_Saml2_AuthnRequestFactory::createFromRequest(
            $originalRequest,
            $identityProvider,
            $proxyServer
        );

        $nameIdPolicy = $enhancedRequest->getNameIdPolicy();
        $this->assertEquals($nameIdPolicy['Format'], 'fooFormat');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('provideKeyExpectations')]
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

    /**
     * @return array
     */
    private function factoryOriginalRequest()
    {
        $originalRequest = new EngineBlock_Saml2_AuthnRequestAnnotationDecorator(new AuthnRequest());

        return $originalRequest;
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
