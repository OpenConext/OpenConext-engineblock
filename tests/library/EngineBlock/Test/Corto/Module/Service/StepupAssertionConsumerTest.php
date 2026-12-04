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

use OpenConext\EngineBlock\Metadata\Entity\IdentityProvider;
use OpenConext\EngineBlock\Metadata\LoaRepository;
use OpenConext\EngineBlock\Service\ProcessingStateHelperInterface;
use OpenConext\EngineBlock\Stepup\StepupGatewayCallOutHelper;
use OpenConext\EngineBlockBundle\Configuration\FeatureConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use SAML2\Assertion;
use SAML2\Constants;
use SAML2\Response;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

class EngineBlock_Test_Corto_Module_Service_StepupAssertionConsumerTest extends TestCase
{
    private const string LOA3 = 'http://test.openconext.nl/assurance/loa3';

    private const string GATEWAY_ENTITY_ID = 'https://gateway.example.org/metadata';

    private $originalDiContainer;

    private $originalLog;

    /** @var EngineBlock_Corto_ProxyServer */
    private $proxyServerMock;

    /** @var EngineBlock_Corto_Module_Bindings */
    private $bindingsModuleMock;

    /** @var ProcessingStateHelperInterface */
    private $processingStateHelperMock;

    public function setUp(): void
    {
        $application = EngineBlock_ApplicationSingleton::getInstance();
        $this->originalDiContainer = $application->getDiContainer();
        $this->originalLog = $application->getLogInstance();

        $features = Phake::mock(FeatureConfiguration::class);
        Phake::when($features)->hasFeature(Phake::anyParameters())->thenReturn(false);
        Phake::when($features)->isEnabled(Phake::anyParameters())->thenReturn(false);

        $diContainer = Phake::mock(EngineBlock_Application_DiContainer::class);
        Phake::when($diContainer)->getFeatureConfiguration()->thenReturn($features);
        Phake::when($diContainer)->getStepupEntityIdOverrideValue()->thenReturn('');
        Phake::when($diContainer)->getStepupIdentityProvider(Phake::anyParameters())
            ->thenReturn(new IdentityProvider(self::GATEWAY_ENTITY_ID));
        $this->setApplicationProperty('_diContainer', $diContainer);
        $application->setLogInstance(Phake::mock(LoggerInterface::class));

        $this->bindingsModuleMock = Phake::mock(EngineBlock_Corto_Module_Bindings::class);
        $this->proxyServerMock = Phake::mock(EngineBlock_Corto_ProxyServer::class);
        Phake::when($this->proxyServerMock)->getBindingsModule()->thenReturn($this->bindingsModuleMock);
        Phake::when($this->proxyServerMock)->getUrl(Phake::anyParameters())->thenReturn('https://engine.example.org/stepup');

        // Reaching the request lookup means the response got past the allowlist guard
        Phake::when($this->proxyServerMock)->getReceivedRequestFromResponse(Phake::anyParameters())
            ->thenThrow(new LogicException('passed the guard'));

        $this->processingStateHelperMock = Phake::mock(ProcessingStateHelperInterface::class);
    }

    public function tearDown(): void
    {
        $this->setApplicationProperty('_diContainer', $this->originalDiContainer);
        $this->setApplicationProperty('_log', $this->originalLog);
    }

    #[DataProvider('unexpectedResponseProvider')]
    public function testUnexpectedResponsesAreRejected(EngineBlock_Saml2_ResponseAnnotationDecorator $response): void
    {
        Phake::when($this->bindingsModuleMock)->receiveResponse(Phake::anyParameters())->thenReturn($response);

        try {
            $this->serve();
            $this->fail('Expected an EngineBlock_Corto_Exception_InvalidStepupCalloutResponse');
        } catch (EngineBlock_Corto_Exception_InvalidStepupCalloutResponse $e) {
            $this->assertSame('Unexpected response received from stepup gateway', $e->getMessage());
        }

        // Nothing is read from or written to the stored login, so the LoA is not updated
        Phake::verifyNoInteraction($this->processingStateHelperMock);
        Phake::verify($this->proxyServerMock, Phake::never())->getReceivedRequestFromResponse(Phake::anyParameters());
    }

    public static function unexpectedResponseProvider(): array
    {
        $transparentError = self::createResponse(Constants::STATUS_RESPONDER, Constants::STATUS_AUTHN_FAILED, 1);
        $transparentError->setIsTransparentErrorResponse(true);

        $transparentSuccess = self::createResponse(Constants::STATUS_SUCCESS, null, 1);
        $transparentSuccess->setIsTransparentErrorResponse(true);

        return [
            'unsigned NoPassive with a LoA3 assertion' => [
                self::createResponse(Constants::STATUS_RESPONDER, Constants::STATUS_NO_PASSIVE, 1),
            ],
            'NoPassive without an assertion' => [
                self::createResponse(Constants::STATUS_RESPONDER, Constants::STATUS_NO_PASSIVE, 0),
            ],
            'transparent MFA error response' => [$transparentError],
            'success flagged as transparent error response' => [$transparentSuccess],
            'success with a subcode' => [
                self::createResponse(Constants::STATUS_SUCCESS, Constants::STATUS_NO_PASSIVE, 1),
            ],
            'success without an assertion' => [
                self::createResponse(Constants::STATUS_SUCCESS, null, 0),
            ],
            'success with two assertions' => [
                self::createResponse(Constants::STATUS_SUCCESS, null, 2),
            ],
        ];
    }

    public function testOnlyResponsesIssuedByTheStepupGatewayAreReceived(): void
    {
        Phake::when($this->bindingsModuleMock)->receiveResponse(Phake::anyParameters())
            ->thenReturn(self::createResponse(Constants::STATUS_SUCCESS, null, 1));

        try {
            $this->serve();
        } catch (LogicException $e) {
            $this->assertSame('passed the guard', $e->getMessage());
        }

        Phake::verify($this->bindingsModuleMock)->receiveResponse(
            Phake::capture($serviceEntityId),
            Phake::capture($expectedDestination),
            Phake::capture($expectedIssuer)
        );
        $this->assertSame(self::GATEWAY_ENTITY_ID, $expectedIssuer);
    }

    public function testVerifiedSuccessResponsePassesTheGuard(): void
    {
        Phake::when($this->bindingsModuleMock)->receiveResponse(Phake::anyParameters())
            ->thenReturn(self::createResponse(Constants::STATUS_SUCCESS, null, 1));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('passed the guard');

        $this->serve();
    }

    #[DataProvider('unlistedErrorStatusProvider')]
    public function testUnlistedErrorStatusesAreRejected(string $statusCode, string $statusMessage): void
    {
        $this->givenReceivedErrorStatus($statusCode, $statusMessage);
        Phake::when($this->proxyServerMock)->getReceivedRequestFromResponse(Phake::anyParameters())
            ->thenReturn(Phake::mock(EngineBlock_Saml2_AuthnRequestAnnotationDecorator::class));

        $this->expectException(EngineBlock_Corto_Exception_InvalidStepupCalloutResponse::class);
        $this->expectExceptionMessage('Invalid status received from stepup gateway');

        try {
            $this->serve();
        } finally {
            Phake::verifyNoInteraction($this->processingStateHelperMock);
        }
    }

    public static function unlistedErrorStatusProvider(): array
    {
        return [
            'AuthnFailed with another message' => ['Responder/AuthnFailed', 'Something else'],
            'NoAuthnContext with a message' => ['Responder/NoAuthnContext', 'Some message'],
            'NoPassive' => ['Responder/NoPassive', EngineBlock_Corto_Module_Bindings::SAML_STATUS_MESSAGE_EMPTY],
            'Requester error' => ['Requester/RequestDenied', EngineBlock_Corto_Module_Bindings::SAML_STATUS_MESSAGE_EMPTY],
        ];
    }

    public function testUserCancelIsHandled(): void
    {
        $this->givenReceivedErrorStatus('Responder/AuthnFailed', 'Authentication cancelled by user');
        Phake::when($this->proxyServerMock)->getReceivedRequestFromResponse(Phake::anyParameters())
            ->thenReturn(Phake::mock(EngineBlock_Saml2_AuthnRequestAnnotationDecorator::class));

        $this->expectException(EngineBlock_Corto_Exception_UserCancelledStepupCallout::class);

        $this->serve();
    }

    public function testNoAuthnContextIsHandled(): void
    {
        $this->givenReceivedErrorStatus(
            'Responder/NoAuthnContext',
            EngineBlock_Corto_Module_Bindings::SAML_STATUS_MESSAGE_EMPTY
        );
        Phake::when($this->proxyServerMock)->getReceivedRequestFromResponse(Phake::anyParameters())
            ->thenReturn(Phake::mock(EngineBlock_Saml2_AuthnRequestAnnotationDecorator::class));

        // Reaching the stored login means the allow_no_token check is performed
        Phake::when($this->processingStateHelperMock)->getStepByRequestId(Phake::anyParameters())
            ->thenThrow(new LogicException('checking allow no token'));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('checking allow no token');

        $this->serve();
    }

    private function givenReceivedErrorStatus(string $statusCode, string $statusMessage): void
    {
        $exception = new EngineBlock_Corto_Exception_ReceivedErrorStatusCode('Response received with Status');
        $exception->setFeedbackStatusCode($statusCode);
        $exception->setFeedbackStatusMessage($statusMessage);
        $exception->setResponse(self::createResponse(Constants::STATUS_RESPONDER, null, 0));

        Phake::when($this->bindingsModuleMock)->receiveResponse(Phake::anyParameters())->thenThrow($exception);
    }

    private static function createResponse(
        string $code,
        ?string $subCode,
        int $assertionCount
    ): EngineBlock_Saml2_ResponseAnnotationDecorator {
        $response = new Response();
        $response->setInResponseTo('_stepup-request-id');
        $response->setStatus(['Code' => $code, 'SubCode' => $subCode, 'Message' => null]);

        $assertions = [];
        for ($i = 0; $i < $assertionCount; $i++) {
            $assertion = new Assertion();
            $assertion->setAuthnContextClassRef(self::LOA3);
            $assertions[] = $assertion;
        }
        $response->setAssertions($assertions);

        return new EngineBlock_Saml2_ResponseAnnotationDecorator($response);
    }

    private function serve(): void
    {
        $stepupGatewayCallOutHelper = (new ReflectionClass(StepupGatewayCallOutHelper::class))
            ->newInstanceWithoutConstructor();

        $service = new EngineBlock_Corto_Module_Service_StepupAssertionConsumer(
            $this->proxyServerMock,
            new Session(new MockArraySessionStorage()),
            $this->processingStateHelperMock,
            $stepupGatewayCallOutHelper,
            new LoaRepository([])
        );

        $service->serve('stepupAssertionConsumerService', Request::create('/'));
    }

    private function setApplicationProperty(string $property, $value): void
    {
        $reflection = new ReflectionProperty(EngineBlock_ApplicationSingleton::class, $property);
        $reflection->setValue(EngineBlock_ApplicationSingleton::getInstance(), $value);
    }
}
