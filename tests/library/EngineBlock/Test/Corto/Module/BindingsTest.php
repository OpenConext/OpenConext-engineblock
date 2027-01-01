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
use OpenConext\EngineBlock\Service\TimeProvider\TimeProvider;
use OpenConext\EngineBlock\Service\Wayf\RememberedIdpCookie;
use OpenConext\EngineBlockBridge\Logger\LoginLogger;
use OpenConext\EngineBlockBundle\Bridge\DiContainerRuntime;
use OpenConext\EngineBlockBundle\Service\WayfRenderer;
use PHPUnit\Framework\TestCase;
use SAML2\Assertion;
use SAML2\Assertion\Validation\ConstraintValidator\NotBefore;
use SAML2\Assertion\Validation\ConstraintValidator\NotOnOrAfter;
use SAML2\Assertion\Validation\Result;
use SAML2\AuthnRequest;
use SAML2\Constants;
use SAML2\Response;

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

    public function setUp(): void
    {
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

    public function testResponseRedirectIsNotSupported()
    {
        $this->expectException(EngineBlock_Corto_Module_Bindings_UnsupportedBindingException::class);

        $response = new EngineBlock_Saml2_ResponseAnnotationDecorator(new Response());
        $response->setDeliverByBinding(Constants::BINDING_HTTP_REDIRECT);

        $remoteEntity = new ServiceProvider('https://sp.example.edu');
        $this->bindings->send($response, $remoteEntity);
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

    private function installRuntime(Twig\Environment $twig): void
    {
        \EngineBlock_ApplicationSingleton::getInstance()->setDiContainerRuntime(new DiContainerRuntime(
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

    public function testResponseSignatureMethodsAreLogged()
    {
        $response = m::mock(Response::class);
        $response->shouldReceive('isMessageConstructedWithSignature')->andReturn(true);
        $response->shouldReceive('getSignatureMethod')->andReturn('http://www.w3.org/2000/09/xmldsig#rsa-sha1');

        $logger = $this->mockLogger();
        $logger->shouldReceive('notice')->once()->with(
            'Received Response from Issuer "https://idp.example.edu" with Response signature method '
            . '"http://www.w3.org/2000/09/xmldsig#rsa-sha1" and Assertion signature method "none"',
            m::type('array')
        );
        $logger->shouldNotReceive('warning');

        $this->logResponseSignatureMethods($response);
    }

    public function testFailureToReadResponseSignatureMethodsIsLoggedAndDoesNotInterruptTheLogin()
    {
        $response = m::mock(Response::class);
        $response->shouldReceive('isMessageConstructedWithSignature')->andThrow(new RuntimeException('unreadable'));

        $logger = $this->mockLogger();
        $logger->shouldReceive('warning')->once()->with(
            'Could not determine the signature methods of the Response from Issuer "https://idp.example.edu": unreadable',
            m::type('array')
        );
        $logger->shouldNotReceive('notice');

        $this->logResponseSignatureMethods($response);
    }

    private function logResponseSignatureMethods(Response $response): void
    {
        $method = new ReflectionMethod(EngineBlock_Corto_Module_Bindings::class, 'logResponseSignatureMethods');
        $method->invoke($this->bindings, 'https://idp.example.edu', $response, null);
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
