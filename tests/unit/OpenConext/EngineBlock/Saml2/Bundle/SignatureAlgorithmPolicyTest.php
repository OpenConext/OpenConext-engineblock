<?php declare(strict_types=1);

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

namespace OpenConext\EngineBlock\Saml2\Bundle;

use PHPUnit\Framework\TestCase;
use SimpleSAML\XMLSecurity\Constants as C;

final class SignatureAlgorithmPolicyTest extends TestCase
{
    private const ECDSA_SHA256 = 'http://www.w3.org/2001/04/xmldsig-more#ecdsa-sha256';

    public function testRedirectVerificationAllowsOnlyTheSupportedRsaSha2Methods(): void
    {
        $policy = new SignatureAlgorithmPolicy([]);
        foreach ([C::SIG_RSA_SHA256, C::SIG_RSA_SHA384, C::SIG_RSA_SHA512] as $allowed) {
            self::assertTrue($policy->supportsRedirectVerification($allowed), $allowed);
        }
        foreach ([C::SIG_RSA_SHA224, C::SIG_HMAC_SHA256, self::ECDSA_SHA256] as $unsupported) {
            self::assertFalse($policy->supportsRedirectVerification($unsupported), $unsupported);
        }
    }

    public function testXmlVerificationEnforcesConfiguredRestrictionsAndRequiresRsa(): void
    {
        $policy = new SignatureAlgorithmPolicy([C::SIG_RSA_SHA384]);
        self::assertTrue($policy->supportsXmlVerification(C::SIG_RSA_SHA256));
        self::assertFalse($policy->supportsXmlVerification(C::SIG_RSA_SHA384));
        self::assertFalse($policy->supportsXmlVerification(C::SIG_HMAC_SHA256));
        self::assertFalse($policy->supportsXmlVerification(self::ECDSA_SHA256));
    }
}
