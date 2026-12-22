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
use OpenConext\EngineBlock\Metadata\IndexedService;
use OpenConext\EngineBlock\Metadata\MetadataRepository\InMemoryMetadataRepository;
use OpenConext\EngineBlock\Request\CorrelationIdServiceInterface;
use OpenConext\EngineBlock\Request\CurrentCorrelationId;
use OpenConext\EngineBlock\Service\CookieService;
use OpenConext\EngineBlock\Service\FeedbackInfoCollectorInterface;
use OpenConext\EngineBlock\Service\FeedbackStateHelperInterface;
use OpenConext\EngineBlock\Service\TimeProvider\TimeProvider;
use OpenConext\EngineBlock\Service\Wayf\RememberedIdpCookie;
use OpenConext\EngineBlockBridge\Logger\LoginLogger;
use OpenConext\EngineBlockBundle\Bridge\DiContainerRuntime;
use OpenConext\EngineBlockBundle\Service\WayfRenderer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use SAML2\Assertion;
use SAML2\AuthnRequest;
use SAML2\Constants;
use SAML2\Response;
use SAML2\XML\saml\Issuer;
use SAML2\XML\saml\NameID;
use Surfnet\SamlBundle\Signing\KeyPair;
use Twig\Environment;

/**
 * Note: this Test only tests setting of NameIDFormat, add other tests if required
 */
class EngineBlock_Test_Corto_ProxyServerTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private const SP_ENTITY_ID = 'https://sp.example.org/metadata';
    private const IDP_ENTITY_ID = 'https://idp.example.org/metadata';
    private const ACS_UNSUPPORTED = 'https://sp.example.org/acs/artifact';
    private const ACS_FIRST_POST = 'https://sp.example.org/acs/first-post';
    private const ACS_INDEXED_POST = 'https://sp.example.org/acs/indexed-two';
    private const ACS_INDEX_ZERO = 'https://sp.example.org/acs/index-zero';
    private const DEFAULT_ASSERTION_LIFETIME = 300;

    private ?DiContainerRuntime $originalDiContainerRuntime = null;

    protected function setUp(): void
    {
        try {
            $this->originalDiContainerRuntime = EngineBlock_ApplicationSingleton::getInstance()->getDiContainerRuntime();
        } catch (RuntimeException) {
            $this->originalDiContainerRuntime = null;
        }
    }

    protected function tearDown(): void
    {
        $application = EngineBlock_ApplicationSingleton::getInstance();
        if ($this->originalDiContainerRuntime !== null) {
            $application->setDiContainerRuntime($this->originalDiContainerRuntime);
        } else {
            (new ReflectionProperty($application, '_diContainerRuntime'))->setValue($application, null);
        }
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

    // getRawGet has no callers in production code; this only pins its behaviour until it is removed.
    public function testGetRawGetKeepsTheQueryStringBytesUndecoded()
    {
        $originalQueryString = $_SERVER['QUERY_STRING'] ?? null;
        $_SERVER['QUERY_STRING'] = 'RelayState=a%20b%2bc&other=a+b&flag&empty=';

        try {
            $rawGet = $this->factoryProxyServer()->getRawGet();
        } finally {
            if ($originalQueryString === null) {
                unset($_SERVER['QUERY_STRING']);
            } else {
                $_SERVER['QUERY_STRING'] = $originalQueryString;
            }
        }

        $this->assertSame(['RelayState' => 'a%20b%2bc', 'other' => 'a+b', 'empty' => ''], $rawGet);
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

    #[Test]
    public function acs_without_explicit_choice_is_the_first_endpoint_with_a_supported_binding(): void
    {
        $this->assertSame(self::ACS_FIRST_POST, $this->acsLocationFor($this->authnRequest()));
    }

    #[Test]
    public function acs_without_protocol_binding_is_treated_as_http_post_for_the_index(): void
    {
        $this->assertSame(self::ACS_INDEXED_POST, $this->acsLocationFor($this->authnRequest(index: 2, binding: null)));
    }

    #[Test]
    public function acs_index_selects_the_endpoint_with_that_index_and_keeps_its_binding(): void
    {
        $acs = $this->acsFor($this->authnRequest(index: 2, binding: Constants::BINDING_HTTP_POST));

        $this->assertSame(self::ACS_INDEXED_POST, $acs->location);
        $this->assertSame(Constants::BINDING_HTTP_POST, $acs->binding);
    }

    #[Test]
    public function acs_index_zero_is_no_explicit_choice(): void
    {
        $this->assertSame(self::ACS_FIRST_POST, $this->acsLocationFor($this->authnRequest(index: 0)));
    }

    #[Test]
    public function acs_unknown_index_falls_back_to_the_default_endpoint(): void
    {
        $this->assertSame(self::ACS_FIRST_POST, $this->acsLocationFor($this->authnRequest(index: 99)));
    }

    #[Test]
    public function acs_index_is_ignored_when_the_requested_protocol_binding_is_not_http_post(): void
    {
        $request = $this->authnRequest(index: 2, binding: Constants::BINDING_HTTP_REDIRECT);

        $this->assertSame(self::ACS_FIRST_POST, $this->acsLocationFor($request));
    }

    #[Test]
    public function acs_index_pointing_at_an_unsupported_binding_is_returned_unchecked(): void
    {
        $acs = $this->acsFor($this->authnRequest(index: 3));

        $this->assertSame(self::ACS_UNSUPPORTED, $acs->location);
        $this->assertSame(Constants::BINDING_HTTP_ARTIFACT, $acs->binding);
    }

    #[Test]
    public function acs_unregistered_location_in_an_unsigned_request_falls_back_to_the_default_endpoint(): void
    {
        $request = $this->authnRequest(index: 2);
        $request->getSspMessage()->setAssertionConsumerServiceURL('https://attacker.example.net/acs');

        $this->assertSame(self::ACS_FIRST_POST, $this->acsLocationFor($request));
    }

    #[Test]
    public function acs_without_any_supported_binding_is_a_proxy_server_error(): void
    {
        $server = $this->proxyServerWithServiceProvider(
            $this->serviceProvider([new IndexedService(self::ACS_UNSUPPORTED, Constants::BINDING_HTTP_ARTIFACT, 3)])
        );

        $this->expectException(EngineBlock_Corto_ProxyServer_Exception::class);
        $this->expectExceptionMessage('No supported binding found for ACS');

        $server->getRequestAssertionConsumer($this->authnRequest());
    }

    #[Test]
    public function a_regular_login_response_is_addressed_to_the_chosen_acs_and_bound_to_the_request(): void
    {
        $request = $this->authnRequest(index: 2);
        $server = $this->proxyServerWithServiceProvider($this->serviceProvider($this->acsList()));
        $before = time();

        $response = $server->createEnhancedResponse($request, $this->sourceResponse());

        $after = time();
        $assertion = $response->getAssertions()[0];
        $confirmationData = $assertion->getSubjectConfirmation()[0]->getSubjectConfirmationData();

        $this->assertSame(self::ACS_INDEXED_POST, $response->getDestination());
        $this->assertSame(self::ACS_INDEXED_POST, $confirmationData->getRecipient());
        $this->assertSame(Constants::BINDING_HTTP_POST, $response->getDeliverByBinding());
        $this->assertSame([self::SP_ENTITY_ID], $assertion->getValidAudiences());
        $this->assertSame('relay-state-of-the-sp', $response->getRelayState());
        $this->assertSame($request->getId(), $response->getInResponseTo());
        $this->assertSame($request->getId(), $confirmationData->getInResponseTo());
        $this->assertNotSame($response->getId(), $assertion->getId());

        $this->assertLessThanOrEqual($before, $assertion->getNotBefore());
        $this->assertGreaterThanOrEqual($before - 2, $assertion->getNotBefore());
        $this->assertSame($assertion->getNotOnOrAfter(), $confirmationData->getNotOnOrAfter());
        $this->assertGreaterThan($assertion->getNotBefore(), $assertion->getNotOnOrAfter());
        $this->assertGreaterThanOrEqual($before + 1, $assertion->getNotOnOrAfter());
        $this->assertLessThanOrEqual($after + self::DEFAULT_ASSERTION_LIFETIME, $assertion->getNotOnOrAfter());
    }

    #[Test]
    public function an_unsolicited_response_has_no_in_response_to_on_response_and_confirmation_data(): void
    {
        $request = $this->authnRequest();
        $request->setUnsolicited();
        $server = $this->proxyServerWithServiceProvider($this->serviceProvider($this->acsList()));

        $solicited = $server->createEnhancedResponse($this->authnRequest(), $this->sourceResponse());
        $unsolicited = $server->createEnhancedResponse($request, $this->sourceResponse());

        $this->assertNotEmpty($solicited->getInResponseTo());
        $this->assertNotEmpty(
            $solicited->getAssertions()[0]->getSubjectConfirmation()[0]->getSubjectConfirmationData()->getInResponseTo()
        );
        $this->assertNull($unsolicited->getInResponseTo());
        $this->assertNull(
            $unsolicited->getAssertions()[0]->getSubjectConfirmation()[0]->getSubjectConfirmationData()->getInResponseTo()
        );
    }

    #[Test]
    public function a_transparent_issuer_response_shows_the_original_idp_as_issuer_and_one_authenticating_authority(): void
    {
        $server = $this->proxyServerWithServiceProvider($this->serviceProvider($this->acsList()));
        $transparentRequest = $this->authnRequest();
        $transparentRequest->setTransparent();

        $internal = $server->createEnhancedResponse($this->authnRequest(), $this->sourceResponse());
        $transparent = $server->createEnhancedResponse($transparentRequest, $this->sourceResponse());

        $this->assertNotSame(self::IDP_ENTITY_ID, $internal->getIssuer()->getValue());
        $this->assertSame($internal->getIssuer()->getValue(), $internal->getAssertions()[0]->getIssuer()->getValue());
        $this->assertSame(self::IDP_ENTITY_ID, $transparent->getIssuer()->getValue());
        $this->assertSame(self::IDP_ENTITY_ID, $transparent->getAssertions()[0]->getIssuer()->getValue());
        $this->assertSame([self::IDP_ENTITY_ID], $internal->getAssertions()[0]->getAuthenticatingAuthority());
        $this->assertSame([self::IDP_ENTITY_ID], $transparent->getAssertions()[0]->getAuthenticatingAuthority());
    }

    #[Test]
    public function a_service_provider_configured_for_transparent_issuer_gets_the_original_idp_as_issuer(): void
    {
        $server = $this->proxyServerWithServiceProvider(
            $this->serviceProvider($this->acsList(), transparentIssuer: true)
        );

        $response = $server->createEnhancedResponse($this->authnRequest(), $this->sourceResponse());

        $this->assertSame(self::IDP_ENTITY_ID, $response->getIssuer()->getValue());
    }

    private function acsFor(EngineBlock_Saml2_AuthnRequestAnnotationDecorator $request): IndexedService
    {
        return $this->proxyServerWithServiceProvider($this->serviceProvider($this->acsList()))
            ->getRequestAssertionConsumer($request);
    }

    private function acsLocationFor(EngineBlock_Saml2_AuthnRequestAnnotationDecorator $request): string
    {
        return $this->acsFor($request)->location;
    }

    /**
     * @return IndexedService[]
     */
    private function acsList(): array
    {
        return [
            new IndexedService(self::ACS_UNSUPPORTED, Constants::BINDING_HTTP_ARTIFACT, 3),
            new IndexedService(self::ACS_FIRST_POST, Constants::BINDING_HTTP_POST, 1),
            new IndexedService(self::ACS_INDEXED_POST, Constants::BINDING_HTTP_POST, 2),
            new IndexedService(self::ACS_INDEX_ZERO, Constants::BINDING_HTTP_POST, 0),
        ];
    }

    private function serviceProvider(array $acsList, bool $transparentIssuer = false): ServiceProvider
    {
        return new ServiceProvider(
            self::SP_ENTITY_ID,
            assertionConsumerServices: $acsList,
            isTransparentIssuer: $transparentIssuer,
        );
    }

    private function authnRequest(
        ?int $index = null,
        ?string $binding = Constants::BINDING_HTTP_POST,
    ): EngineBlock_Saml2_AuthnRequestAnnotationDecorator {
        $request = new AuthnRequest();
        $request->setId('_request-' . bin2hex(random_bytes(8)));
        $issuer = new Issuer();
        $issuer->setValue(self::SP_ENTITY_ID);
        $request->setIssuer($issuer);
        $request->setRelayState('relay-state-of-the-sp');
        $request->setProtocolBinding($binding);
        $request->setAssertionConsumerServiceIndex($index);

        return new EngineBlock_Saml2_AuthnRequestAnnotationDecorator($request);
    }

    private function sourceResponse(): EngineBlock_Saml2_ResponseAnnotationDecorator
    {
        $nameId = new NameID();
        $nameId->setValue('idp-name-id');
        $nameId->setFormat(Constants::NAMEID_PERSISTENT);

        $assertion = new Assertion();
        $assertion->setNameId($nameId);
        $assertion->setAuthnInstant(time() - 60);
        $assertion->setAuthnContextClassRef(Constants::AC_PASSWORD);
        $assertion->setAttributes(['urn:mace:dir:attribute-def:uid' => ['jdoe']]);

        $issuer = new Issuer();
        $issuer->setValue(self::IDP_ENTITY_ID);
        $response = new Response();
        $response->setIssuer($issuer);
        $response->setAssertions([$assertion]);
        $response->setStatus(['Code' => Constants::STATUS_SUCCESS]);

        return new EngineBlock_Saml2_ResponseAnnotationDecorator($response);
    }

    private function proxyServerWithServiceProvider(ServiceProvider $serviceProvider): EngineBlock_Corto_ProxyServer
    {
        $twig = $this->createStub(Environment::class);
        $application = EngineBlock_ApplicationSingleton::getInstance();
        $application->setDiContainerRuntime(new DiContainerRuntime(
            $twig,
            $this->createStub(WayfRenderer::class),
            $this->createStub(CorrelationIdServiceInterface::class),
            new CurrentCorrelationId(),
            $this->createStub(FeedbackStateHelperInterface::class),
            $this->createStub(FeedbackInfoCollectorInterface::class),
            $this->createStub(LoginLogger::class),
            new RememberedIdpCookie(
                $this->createStub(TimeProvider::class),
                $this->createStub(CookieService::class),
                7776000,
                16,
                'engine.example.org',
                '/',
                true,
            ),
        ));

        $server = new EngineBlock_Corto_ProxyServer($twig);
        $server->setRepository(new InMemoryMetadataRepository(
            [new IdentityProvider(self::IDP_ENTITY_ID)],
            [$serviceProvider]
        ));
        $server->setBindingsModule(new EngineBlock_Corto_Module_Bindings($server));

        return $server;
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
