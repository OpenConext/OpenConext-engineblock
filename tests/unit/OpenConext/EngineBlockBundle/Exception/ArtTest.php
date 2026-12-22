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

namespace OpenConext\EngineBlockBundle\Tests;

use EngineBlock_Corto_Exception_InvalidAttributeValue;
use EngineBlock_Corto_Exception_InvalidStepupCalloutResponse;
use EngineBlock_Corto_Exception_InvalidStepupLoaLevel;
use EngineBlock_Corto_Exception_NoConsentProvided;
use EngineBlock_Corto_Exception_ReceivedErrorStatusCode;
use EngineBlock_Corto_Exception_UserCancelledStepupCallout;
use EngineBlock_Corto_Module_Bindings_ClockIssueException;
use EngineBlock_Corto_Module_Bindings_UnsupportedBindingException;
use Exception;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use OpenConext\EngineBlock\Exception\InvalidRequestMethodException;
use OpenConext\EngineBlock\Exception\MissingParameterException;
use OpenConext\EngineBlockBundle\Exception\Art;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

class ArtTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    #[Group('art')]
    #[Test]
    public function art_code_is_numeric()
    {
        $this->assertTrue(is_numeric(Art::forException(new Exception)), 'Expected numeric Art code');
    }

    #[Group('art')]
    #[Test]
    public function art_code_is_distinct_per_exception_type()
    {
        $this->assertNotSame(
            Art::forException(new Exception('same message')),
            Art::forException(new RuntimeException('same message')),
            'Expected different art code for different exception type'
        );
    }

    #[Group('art')]
    #[Test]
    public function art_code_is_distinct_per_message()
    {
        $this->assertNotSame(
            Art::forException(new Exception('one')),
            Art::forException(new Exception('two')),
            'Expected different art code for different exception message'
        );
    }

    #[Group('art')]
    #[Test]
    public function the_same_message_has_a_fixed_code_per_exception_class()
    {
        $this->assertSame('53863', Art::forException(new Exception('one')));
        $this->assertSame('35640', Art::forException(new RuntimeException('one')));
    }

    #[DataProvider('publicErrorsWithCodesMeasuredOnCorto')]
    #[Group('art')]
    #[Test]
    public function public_error_translates_to_the_code_measured_on_corto(Throwable $exception, string $expectedArtCode)
    {
        $this->assertSame($expectedArtCode, Art::forException($exception));
    }

    public static function publicErrorsWithCodesMeasuredOnCorto(): array
    {
        $cancelledByUser = new EngineBlock_Corto_Exception_ReceivedErrorStatusCode('Response received with Status: Responder/AuthnFailed - Authentication cancelled by user');
        $cancelledByUser->setFeedbackStatusCode('Responder/AuthnFailed');
        $cancelledByUser->setFeedbackStatusMessage('Authentication cancelled by user');

        $clockMessage = 'Response processing failed: "Invalid Assertion in SAML Response, errors: "%s""';
        $shibMdMessage = '%s attribute value "%s" is not allowed by configured ShibMdScopes for IdP "%s"';

        return [
            'SSO: SAMLRequest missing (SsoRequestValidator, ClearErrorMessages.feature)' => [
                new MissingParameterException('The parameter "SAMLRequest" is missing on the SAML SSO request'),
                '41946',
            ],
            'SSO: HTTP method not supported (SsoRequestValidator)' => [
                new InvalidRequestMethodException('The HTTP request method "PUT" is not supported on this SAML SSO endpoint'),
                '36165',
            ],
            'ACS: SAMLResponse missing (AcsRequestValidator, ClearErrorMessages.feature)' => [
                new MissingParameterException('The parameter "SAMLResponse" is missing on the SAML ACS request'),
                '16088',
            ],
            'ACS: HTTP method not supported (AcsRequestValidator)' => [
                new InvalidRequestMethodException('The HTTP request method "PUT" is not supported on this SAML ACS endpoint'),
                '42395',
            ],
            'Consent: not given (ProcessConsent)' => [
                new EngineBlock_Corto_Exception_NoConsentProvided('No consent given...'),
                '32258',
            ],
            'Bindings: assertion not yet valid (Bindings::receiveResponse, ClearErrorMessages.feature)' => [
                new EngineBlock_Corto_Module_Bindings_ClockIssueException(
                    sprintf($clockMessage, 'Received an assertion that is valid in the future. Check clock synchronization on IdP and SP.')
                ),
                '44601',
            ],
            'Bindings: assertion expired (Bindings::receiveResponse, ClearErrorMessages.feature)' => [
                new EngineBlock_Corto_Module_Bindings_ClockIssueException(
                    sprintf($clockMessage, 'Received an assertion that has expired. Check clock synchronization on IdP and SP.')
                ),
                '44601',
            ],
            'Bindings: unsupported binding (Bindings::receiveRequest)' => [
                new EngineBlock_Corto_Module_Bindings_UnsupportedBindingException('Unsupported Binding used'),
                '19865',
            ],
            'Bindings: response via HTTP redirect (Bindings::send)' => [
                new EngineBlock_Corto_Module_Bindings_UnsupportedBindingException('May not send a response via HTTP redirect'),
                '36935',
            ],
            'Step-up: cancelled by user (StepupAssertionConsumer)' => [
                new EngineBlock_Corto_Exception_UserCancelledStepupCallout('User cancelled Stepup authentication callout', $cancelledByUser),
                '98872',
            ],
            'Step-up: loa level not met (StepupAssertionConsumer)' => [
                new EngineBlock_Corto_Exception_InvalidStepupLoaLevel('Invalid loa level encountered during Stepup authentication callout', $cancelledByUser),
                '36882',
            ],
            'Step-up: invalid gateway status (StepupAssertionConsumer)' => [
                new EngineBlock_Corto_Exception_InvalidStepupCalloutResponse(
                    "Invalid status received from stepup gateway: 'Responder/AuthnFailed' 'Authentication cancelled by user' ",
                    $cancelledByUser
                ),
                '15381',
            ],
            'Input filter: schacHomeOrganization out of scope (ClearErrorMessages.feature)' => [
                new EngineBlock_Corto_Exception_InvalidAttributeValue(
                    sprintf($shibMdMessage, 'schacHomeOrganization', 'out-of-scope', 'https://dummy-idp.example.org/metadata'),
                    'schacHomeOrganization',
                    'out-of-scope'
                ),
                '39211',
            ],
            'Input filter: eduPersonPrincipalName out of scope (ClearErrorMessages.feature)' => [
                new EngineBlock_Corto_Exception_InvalidAttributeValue(
                    sprintf($shibMdMessage, 'eduPersonPrincipalName', 'name@out-of-scope', 'https://dummy-idp.example.org/metadata'),
                    'eduPersonPrincipalName',
                    'name@out-of-scope'
                ),
                '25138',
            ],
        ];
    }

    #[DataProvider('variablePartsBetweenQuotes')]
    #[Group('art')]
    #[Test]
    public function variable_parts_between_quotes_do_not_change_the_code(Throwable $exception, string $expectedArtCode)
    {
        $this->assertSame($expectedArtCode, Art::forException($exception));
    }

    public static function variablePartsBetweenQuotes(): array
    {
        $scopeMessage = 'schacHomeOrganization attribute value "%s" is not allowed by configured ShibMdScopes for IdP "%s"';

        return [
            'single quotes' => [new Exception('This is a \'nice\' message'), '27237'],
            'double quotes' => [new Exception('This is a "real" message'), '27237'],
            'two quoted parts' => [new Exception('This is a "re"X"al" message'), '27237'],
            'mixed quotes' => [new Exception('This is a "re\'X\'al" message'), '27237'],
            'empty quotes' => [new Exception('This is a "" message'), '27237'],
            'other SP and IdP in a real scope error' => [
                new EngineBlock_Corto_Exception_InvalidAttributeValue(
                    sprintf($scopeMessage, 'other.example.org', 'https://another-idp.example.net/entity'),
                    'schacHomeOrganization',
                    'other.example.org'
                ),
                '39211',
            ],
            'other method in a real SSO method error' => [
                new InvalidRequestMethodException('The HTTP request method "DELETE" is not supported on this SAML SSO endpoint'),
                '36165',
            ],
        ];
    }

    #[Group('art')]
    #[Test]
    public function unquoted_variable_text_changes_the_code()
    {
        $this->assertNotSame(
            Art::forException(new Exception('The signature method rsa-sha1 is not supported')),
            Art::forException(new Exception('The signature method rsa-md5 is not supported'))
        );
    }
}
