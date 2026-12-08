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

use Mockery as m;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use OpenConext\EngineBlock\Metadata\Entity\IdentityProvider;
use OpenConext\EngineBlock\Metadata\Entity\ServiceProvider;
use OpenConext\EngineBlock\Request\CorrelationIdServiceInterface;
use OpenConext\EngineBlock\Request\CurrentCorrelationId;
use OpenConext\EngineBlock\Service\CookieService;
use OpenConext\EngineBlock\Service\FeedbackInfoCollectorInterface;
use OpenConext\EngineBlock\Service\FeedbackStateHelperInterface;
use OpenConext\EngineBlock\Service\MfaHelperInterface;
use OpenConext\EngineBlock\Service\TimeProvider\TimeProvider;
use OpenConext\EngineBlock\Service\Wayf\RememberedIdpCookie;
use OpenConext\EngineBlockBridge\Logger\LoginLogger;
use OpenConext\EngineBlockBundle\Bridge\DiContainerRuntime;
use OpenConext\EngineBlockBundle\Configuration\FeatureConfiguration;
use OpenConext\EngineBlockBundle\Service\WayfRenderer;
use PHPUnit\Framework\TestCase;
use RobRichards\XMLSecLibs\XMLSecurityKey;
use SAML2\Assertion;
use SAML2\Assertion\Validation\ConstraintValidator\NotBefore;
use SAML2\Assertion\Validation\ConstraintValidator\NotOnOrAfter;
use SAML2\Assertion\Validation\Result;
use SAML2\AuthnRequest;
use SAML2\Constants;
use SAML2\Response;
use SAML2\XML\saml\Issuer;

/**
 * @todo test all other functionalities of Bindings, currently tests a small part of redirection
 */
class EngineBlock_Test_Corto_Module_BindingsTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    /**
     * @var EngineBlock_Corto_Module_Bindings
     */
    private $bindings;

    /**
     * @var EngineBlock_Corto_ProxyServer
     */
    private $proxyServer;

    private $originalDiContainer;

    private $originalServer;

    private $originalPost;

    public function setUp(): void
    {
        $this->originalDiContainer = EngineBlock_ApplicationSingleton::getInstance()->getDiContainer();
        $this->originalServer = $_SERVER;
        $this->originalPost = $_POST;
        $this->proxyServer = Phake::mock('EngineBlock_Corto_ProxyServer');
        Phake::when($this->proxyServer)->getSigningCertificates(false)->thenReturn(
            new EngineBlock_X509_KeyPair(
                new EngineBlock_X509_Certificate(openssl_x509_read(file_get_contents(__DIR__.'/test.pem.crt'))),
                new EngineBlock_X509_PrivateKey(__DIR__.'/test.pem.key')
            )
        );
        Phake::when($this->proxyServer)->getConfig('WantsAuthnRequestsSigned')->thenReturn(false);

        $this->installRuntime($this->createStub(Twig\Environment::class));

        $this->bindings = new EngineBlock_Corto_Module_Bindings($this->proxyServer);
    }

    public function tearDown(): void
    {
        $this->setDiContainer($this->originalDiContainer);
        $_SERVER = $this->originalServer;
        $_POST = $this->originalPost;
    }

    public function testResponseRedirectIsNotSupported()
    {
        $this->expectException(EngineBlock_Corto_Module_Bindings_UnsupportedBindingException::class);

        $response = new EngineBlock_Saml2_ResponseAnnotationDecorator(new Response());
        $response->setDeliverByBinding(Constants::BINDING_HTTP_REDIRECT);

        $remoteEntity = new ServiceProvider('https://sp.example.edu');
        $this->bindings->send($response, $remoteEntity);
    }

    public function testReceiveInternalResponseThrowsWhenNoInternalResponseIsParked(): void
    {
        $this->expectException(EngineBlock_Corto_Module_Bindings_Exception::class);

        $this->bindings->receiveInternalResponse();
    }

    public function testReceiveInternalResponseReturnsAndConsumesParkedResponse(): void
    {
        $response = new EngineBlock_Saml2_ResponseAnnotationDecorator(new Response());
        $this->bindings->registerInternalBindingMessage(EngineBlock_Corto_Module_Bindings::KEY_RESPONSE, $response);

        $this->assertSame($response, $this->bindings->receiveInternalResponse());

        $this->expectException(EngineBlock_Corto_Module_Bindings_Exception::class);
        $this->bindings->receiveInternalResponse();
    }

    /**
     * We specifically test for some error / validation messages to have a certain value,
     * and throw a custom exception if that is the case. For example we did this to show a
     * custom user facing error page when the received SAML Response contains an assertion
     * from the past or future.
     *
     * This test simply verifies if the error message that is yielded from the SAML2 library
     * did not change, effectively changing behaviour of EB.
     *
     * Disclaimer, this is not a pure unit test in the sense it tests a specific feature of
     * Bindings. This however seemed the most logical place to put it.
     */
    public function test_saml2_library_error_messages_we_specifically_test_have_not_changed()
    {
        $assertion = m::mock(Assertion::class);
        $assertion
            ->shouldReceive('getNotBefore')
            // Unix timestamp: 9000000000 translates to: 11/20/2286 @ 5:46pm (UTC)
            ->andReturn(9999999999);

        $assertion
            ->shouldReceive('getNotOnOrAfter')
            // Unix timestamp: 1 translates to: 01/01/1970 @ 12:00am (UTC)
            ->andReturn(1);

        $result = new Result();
        $notBefore = new NotBefore();
        $notOnOrAfter = new NotOnOrAfter();

        $notBefore->validate($assertion, $result);
        $this->assertEquals(
            'Received an assertion that is valid in the future. Check clock synchronization on IdP and SP.',
            $result->getErrors()[0]
        );

        $notOnOrAfter->validate($assertion, $result);
        $this->assertEquals(
            'Received an assertion that has expired. Check clock synchronization on IdP and SP.',
            $result->getErrors()[1]
        );
    }

    /**
     * Provides a list of paths to response xml files and certificate files
     *
     * @return array
     */
    public function responseProvider()
    {
        $responseFiles = array();
        $certificateFiles = array();
        $responsesDir = TEST_RESOURCES_DIR.'/saml/responses';
        $defaultCertFile = $responsesDir.'/defaultCert';
        $responsesDirIterator = new DirectoryIterator($responsesDir);
        /** @var $responseFile DirectoryIterator */
        foreach ($responsesDirIterator as $responseFile) {
            if ($responseFile->isFile() && !$responseFile->isDot()) {
                $extension = substr($responseFile->getFilename(), -3);
                $fileNameWithoutExtension = substr($responseFile->getFilename(), 0, -4);

                if ($extension == 'cer' || $extension == 'pem') {
                    $certificateFiles[$fileNameWithoutExtension] = $responseFile->getRealPath();
                } elseif ($extension == 'xml') {
                    $responseFiles[$fileNameWithoutExtension] = $responseFile->getRealPath();

                    // Set default certificate, can be overridden by adding a certificate with the same name as the response
                    if (!isset($certificateFiles[$fileNameWithoutExtension])) {
                        $certificateFiles[$fileNameWithoutExtension] = $defaultCertFile;
                    }
                }
            }
        }

        return array_merge_recursive($responseFiles, $certificateFiles);
    }

    public function testAzureDomainHintIsAppendedToRedirectUrl()
    {
        $authnRequest = new AuthnRequest();
        $authnRequest->setDestination('https://login.microsoftonline.com/tenant-id/saml2');

        $request = new EngineBlock_Saml2_AuthnRequestAnnotationDecorator($authnRequest);
        $request->setDeliverByBinding(Constants::BINDING_HTTP_REDIRECT);

        $idp = new IdentityProvider(
            entityId: 'https://idp.example.com',
            azureDomainHint: 'hartingcollege.nl'
        );

        $this->bindings->send($request, $idp);

        Phake::verify($this->proxyServer)->redirect(
            Phake::capture($redirectUrl),
            Phake::capture($capturedMessage)
        );

        $parsed = parse_url($redirectUrl);
        $this->assertArrayHasKey('query', $parsed, 'Redirect URL must have a query string');
        parse_str($parsed['query'], $params);
        $this->assertArrayHasKey('whr', $params, 'whr query parameter must be present');
        $this->assertSame('hartingcollege.nl', $params['whr']);
    }

    public function testAzureDomainHintIsNotAddedWhenNotConfigured()
    {
        $authnRequest = new AuthnRequest();
        $authnRequest->setDestination('https://idp.example.com/sso');

        $request = new EngineBlock_Saml2_AuthnRequestAnnotationDecorator($authnRequest);
        $request->setDeliverByBinding(Constants::BINDING_HTTP_REDIRECT);

        $idp = new IdentityProvider('https://idp.example.com');

        $this->bindings->send($request, $idp);

        Phake::verify($this->proxyServer)->redirect(
            Phake::capture($redirectUrl),
            Phake::capture($capturedMessage)
        );

        $this->assertStringNotContainsString('whr=', $redirectUrl);
    }

    public function testAzureDomainHintWhrParamIsCorrectlyUrlEncoded()
    {
        $authnRequest = new AuthnRequest();
        $authnRequest->setDestination('https://login.microsoftonline.com/tenant-id/saml2');

        $request = new EngineBlock_Saml2_AuthnRequestAnnotationDecorator($authnRequest);
        $request->setDeliverByBinding(Constants::BINDING_HTTP_REDIRECT);

        $idp = new IdentityProvider(
            entityId: 'https://idp.example.com',
            azureDomainHint: 'example.nl'
        );

        $this->bindings->send($request, $idp);

        Phake::verify($this->proxyServer)->redirect(
            Phake::capture($redirectUrl),
            Phake::capture($capturedMessage)
        );

        $parsed = parse_url($redirectUrl);
        $this->assertArrayHasKey('query', $parsed, 'Redirect URL must have a query string');
        parse_str($parsed['query'], $params);
        $this->assertArrayHasKey('whr', $params, 'whr query parameter must be present');
        $this->assertSame('example.nl', $params['whr']);
    }

    public function testHttpPostPassesRelayStateAndReturnAsTemplateVariablesWithoutHtml()
    {
        $twig = $this->createMock(Twig\Environment::class);
        $twig->expects($this->once())
            ->method('render')
            ->with(
                '@theme/Authentication/View/Proxy/form.html.twig',
                $this->callback(function (array $parameters) {
                    $this->assertSame('relay"state<>&', $parameters['relayState']);
                    $this->assertSame('https://engine.example.org/processed', $parameters['return']);
                    $this->assertArrayNotHasKey('xtra', $parameters);
                    $this->assertSame('SAMLResponse', $parameters['name']);
                    $this->assertSame(base64_encode(base64_decode($parameters['message'], true)), $parameters['message']);
                    return true;
                })
            )
            ->willReturn('rendered');

        $response = $this->createPostResponse();
        $response->setReturn('https://engine.example.org/processed');
        $response->setDeliverByBinding(Constants::BINDING_HTTP_POST);
        $response->getSspMessage()->setRelayState('relay"state<>&');

        $this->createBindingsWithTwig($twig)->send($response, new ServiceProvider('https://sp.example.edu'));

        Phake::verify($this->proxyServer)->sendOutput('rendered');
    }

    public function testHttpPostPassesNoRelayStateOrReturnWhenAbsent()
    {
        $twig = $this->createMock(Twig\Environment::class);
        $twig->expects($this->once())
            ->method('render')
            ->with(
                '@theme/Authentication/View/Proxy/form.html.twig',
                $this->callback(function (array $parameters) {
                    $this->assertNull($parameters['relayState']);
                    $this->assertNull($parameters['return']);
                    return true;
                })
            )
            ->willReturn('rendered');

        $response = $this->createPostResponse();
        $response->setReturn('  ');
        $response->setDeliverByBinding(Constants::BINDING_HTTP_POST);

        $this->createBindingsWithTwig($twig)->send($response, new ServiceProvider('https://sp.example.edu'));
    }

    private function installRuntime(Twig\Environment $twig, ?CorrelationIdServiceInterface $correlationIdService = null): void
    {
        \EngineBlock_ApplicationSingleton::getInstance()->setDiContainerRuntime(new DiContainerRuntime(
            $twig,
            $this->createStub(WayfRenderer::class),
            $correlationIdService ?? $this->createStub(CorrelationIdServiceInterface::class),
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
    }

    private function createPostResponse(): EngineBlock_Saml2_ResponseAnnotationDecorator
    {
        $sspResponse = new Response();
        $sspResponse->setDestination('https://sp.example.edu/acs');

        return new EngineBlock_Saml2_ResponseAnnotationDecorator($sspResponse);
    }

    private function createBindingsWithTwig(Twig\Environment $twig): EngineBlock_Corto_Module_Bindings
    {
        $this->installRuntime($twig);

        Phake::when($this->proxyServer)->getLogger()->thenReturn($this->createStub(Psr\Log\LoggerInterface::class));

        return new EngineBlock_Corto_Module_Bindings($this->proxyServer);
    }

    public function testOldSpIssueInstantLogsWarningOnly()
    {
        $logger = $this->mockLogger();
        $logger->shouldReceive('warning')->once()->with(m::pattern('/is \d+ seconds \(more than 24 hours\) in the past/'));
        $logger->shouldNotReceive('notice');

        $this->checkIssueInstant(time() - 90000, 'SP', 'https://sp.example.edu');
    }

    public function testRecentSpIssueInstantLogsNoticeOnly()
    {
        $logger = $this->mockLogger();
        $logger->shouldReceive('notice')->once()->with(m::pattern('/clock synchronization issues/'));
        $logger->shouldNotReceive('warning');

        $this->checkIssueInstant(time() - 600, 'SP', 'https://sp.example.edu');
    }

    public function testOldIdpIssueInstantLogsGenericNoticeNotWarning()
    {
        $logger = $this->mockLogger();
        $logger->shouldReceive('notice')->once()->with(m::pattern('/clock synchronization issues/'));
        $logger->shouldNotReceive('warning');

        $this->checkIssueInstant(time() - 90000, 'IdP', 'https://idp.example.edu');
    }

    public function testFreshSpIssueInstantLogsNothing()
    {
        $logger = $this->mockLogger();
        $logger->shouldNotReceive('warning');
        $logger->shouldNotReceive('notice');

        $this->checkIssueInstant(time(), 'SP', 'https://sp.example.edu');
    }

    public function testNoPassiveResponseIsRebuiltWithoutUntrustedContent()
    {
        $received = $this->createForgedErrorResponse(Constants::STATUS_RESPONDER, Constants::STATUS_NO_PASSIVE, 'No passive');

        $response = $this->receiveForgedResponse($received, false);

        $this->assertRebuiltWithoutUntrustedContent($received, $response);
        $this->assertFalse($response->isTransparentErrorResponse());
    }

    public function testTransparentMfaErrorResponseIsRebuiltWithoutUntrustedContent()
    {
        $received = $this->createForgedErrorResponse(Constants::STATUS_RESPONDER, Constants::STATUS_AUTHN_FAILED, 'Failed');

        $response = $this->receiveForgedResponse($received, true);

        $this->assertRebuiltWithoutUntrustedContent($received, $response);
        $this->assertTrue($response->isTransparentErrorResponse());
    }

    public function testErrorStatusExceptionCarriesRebuiltResponseWithoutUntrustedContent()
    {
        $received = $this->createForgedErrorResponse(
            Constants::STATUS_RESPONDER,
            Constants::STATUS_AUTHN_FAILED,
            'Authentication cancelled by user'
        );

        try {
            $this->receiveForgedResponse($received, false);
            $this->fail('Expected an EngineBlock_Corto_Exception_ReceivedErrorStatusCode');
        } catch (EngineBlock_Corto_Exception_ReceivedErrorStatusCode $exception) {
            $this->assertSame('Responder/AuthnFailed', $exception->getFeedbackStatusCode());
            $this->assertSame('Authentication cancelled by user', $exception->getFeedbackStatusMessage());
            $this->assertRebuiltWithoutUntrustedContent($received, $exception->getResponse());

            // The feedback info is stored in the session, make sure no untrusted content survives that.
            $stored = unserialize(serialize($exception->getFeedbackInfo()['AuthnFailedResponse']));
            $this->assertRebuiltWithoutUntrustedContent($received, $stored);
        }
    }

    private function assertRebuiltWithoutUntrustedContent(
        Response $received,
        EngineBlock_Saml2_ResponseAnnotationDecorator $response
    ): void {
        $this->assertSame([], $response->getAssertions());
        $this->assertFalse($response->getSspMessage()->isMessageConstructedWithSignature());

        $xml = $response->getSspMessage()->toUnsignedXML()->ownerDocument->saveXML();
        $this->assertStringNotContainsString('Assertion', $xml);
        $this->assertStringNotContainsString('Signature', $xml);
        $this->assertStringNotContainsString('loa3', $xml);

        $this->assertSame($received->getStatus(), $response->getStatus());
        $this->assertSame($received->getInResponseTo(), $response->getInResponseTo());
        $this->assertSame($received->getIssuer()->getValue(), $response->getIssuer()->getValue());
        $this->assertSame($received->getId(), $response->getId());
        $this->assertSame($received->getIssueInstant(), $response->getIssueInstant());
        $this->assertSame($received->getDestination(), $response->getDestination());
    }

    public function testResponseFromAnUnexpectedIssuerIsRejectedBeforeItIsVerified()
    {
        $received = $this->createForgedErrorResponse(Constants::STATUS_RESPONDER, Constants::STATUS_NO_AUTHN_CONTEXT, 'No token');

        $correlationIdService = $this->createMock(CorrelationIdServiceInterface::class);
        $correlationIdService->expects($this->once())->method('resolve')->with('_stepup-request-id');
        $this->installRuntime($this->createStub(Twig\Environment::class), $correlationIdService);

        $this->expectException(EngineBlock_Corto_Exception_InvalidStepupCalloutResponse::class);
        $this->expectExceptionMessage('expected a response from "https://other-gateway.example.org/metadata"');

        $this->receiveForgedResponse($received, false, 'https://other-gateway.example.org/metadata');
    }

    public function testResponseFromTheExpectedIssuerIsProcessedAsBefore()
    {
        $received = $this->createForgedErrorResponse(Constants::STATUS_RESPONDER, Constants::STATUS_NO_PASSIVE, 'No passive');

        $response = $this->receiveForgedResponse($received, false, 'https://gateway.example.org/metadata');

        $this->assertRebuiltWithoutUntrustedContent($received, $response);
    }

    private function createForgedErrorResponse(string $code, string $subCode, string $message): Response
    {
        $issuer = new Issuer();
        $issuer->setValue('https://gateway.example.org/metadata');

        $assertion = new Assertion();
        $assertion->setIssuer($issuer);
        $assertion->setAuthnContextClassRef('http://example.org/assurance/loa3');

        $response = new Response();
        $response->setId('_forged-response-id');
        $response->setIssueInstant(time());
        $response->setIssuer($issuer);
        $response->setDestination('https://engine.example.org/authentication/stepup/consume-assertion');
        $response->setInResponseTo('_stepup-request-id');
        $response->setStatus(['Code' => $code, 'SubCode' => $subCode, 'Message' => $message]);
        $response->setAssertions([$assertion]);

        return $response;
    }

    private function receiveForgedResponse(Response $response, bool $isMfaTransparent, ?string $expectedIssuer = null)
    {
        $signingKey = new XMLSecurityKey(XMLSecurityKey::RSA_SHA256, ['type' => 'private']);
        $signingKey->loadKey(__DIR__ . '/test.pem.key', true);
        $response->setSignatureKey($signingKey);

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['SAMLResponse' => base64_encode($response->toSignedXML()->ownerDocument->saveXML())];

        $featureConfiguration = Phake::mock(FeatureConfiguration::class);
        Phake::when($featureConfiguration)->isEnabled(Phake::anyParameters())->thenReturn(false);

        $mfaHelper = Phake::mock(MfaHelperInterface::class);
        Phake::when($mfaHelper)->isTransparent(Phake::anyParameters())->thenReturn($isMfaTransparent);

        $diContainer = Phake::mock(EngineBlock_Application_DiContainer::class);
        Phake::when($diContainer)->getFeatureConfiguration()->thenReturn($featureConfiguration);
        Phake::when($diContainer)->getStepupIdentityProvider(Phake::anyParameters())
            ->thenReturn(new IdentityProvider('https://gateway.example.org/metadata'));
        Phake::when($diContainer)->getTimeProvider()->thenReturn(new TimeProvider());
        Phake::when($diContainer)->getMfaHelper()->thenReturn($mfaHelper);
        $this->setDiContainer($diContainer);

        $originalRequest = new AuthnRequest();
        $spIssuer = new Issuer();
        $spIssuer->setValue('https://sp.example.edu');
        $originalRequest->setIssuer($spIssuer);

        Phake::when($this->proxyServer)->getLogger()->thenReturn($this->createStub(Psr\Log\LoggerInterface::class));
        Phake::when($this->proxyServer)->getSigningCertificates(Phake::anyParameters())->thenReturn(
            new EngineBlock_X509_KeyPair(
                new EngineBlock_X509_Certificate(openssl_x509_read(file_get_contents(__DIR__.'/test.pem.crt'))),
                new EngineBlock_X509_PrivateKey(__DIR__.'/test.pem.key')
            )
        );
        Phake::when($this->proxyServer)->findRequestFromRequestId('_stepup-request-id')
            ->thenReturn(new EngineBlock_Saml2_AuthnRequestAnnotationDecorator($originalRequest));

        $bindings = new EngineBlock_Corto_Module_Bindings($this->proxyServer);

        return $bindings->receiveResponse(
            'https://engine.example.org/authentication/stepup/metadata',
            'https://engine.example.org/authentication/stepup/consume-assertion',
            $expectedIssuer
        );
    }

    private function setDiContainer($diContainer): void
    {
        $property = new ReflectionProperty(EngineBlock_ApplicationSingleton::class, '_diContainer');
        $property->setValue(EngineBlock_ApplicationSingleton::getInstance(), $diContainer);
    }

    private function mockLogger()
    {
        $logger = m::mock();

        $loggerProperty = new ReflectionProperty(EngineBlock_Corto_Module_Bindings::class, '_logger');
        $loggerProperty->setValue($this->bindings, $logger);

        return $logger;
    }

    private function checkIssueInstant($issueInstant, $type, $entityId)
    {
        $method = new ReflectionMethod(EngineBlock_Corto_Module_Bindings::class, '_checkIssueInstant');
        $method->invoke($this->bindings, $issueInstant, $type, $entityId);
    }
}
