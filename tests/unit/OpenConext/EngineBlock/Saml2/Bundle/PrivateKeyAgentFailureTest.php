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

use EngineBlock_Test_Saml2_AgentFailure;
use LogicException;
use RuntimeException;
use PHPUnit\Framework\TestCase;
use SimpleSAML\XMLSecurity\Exception\AgentUnavailableException;
use SimpleSAML\XMLSecurity\Exception\PrivateKeyAgentExceptionInterface;

final class PrivateKeyAgentFailureTest extends TestCase
{
    public function testDirectAgentFailure(): void
    {
        $agent = new AgentUnavailableException('Service unavailable');
        self::assertSame($agent, PrivateKeyAgentFailure::find($agent));
        self::assertSame('AgentUnavailableException: Service unavailable', PrivateKeyAgentFailure::describe($agent));
    }

    public function testNestedAgentFailureExposesOnlyItsOwnDiagnostic(): void
    {
        $agent = new AgentUnavailableException('Service unavailable', 0, new RuntimeException('private transport detail'));
        $outer = new RuntimeException('private caller detail', 0, new RuntimeException('signing failed', 0, $agent));

        $found = PrivateKeyAgentFailure::find($outer);
        self::assertSame($agent, $found);
        $description = PrivateKeyAgentFailure::describe($found);
        self::assertSame('AgentUnavailableException: Service unavailable', $description);
        self::assertStringNotContainsString('private', $description);
    }

    public function testChainWithoutAgentFailure(): void
    {
        self::assertNull(PrivateKeyAgentFailure::find(new RuntimeException('outer', 0, new LogicException('inner'))));
    }

    public function testGlobalClassNameIsPreserved(): void
    {
        $failure = new EngineBlock_Test_Saml2_AgentFailure('Agent unavailable');
        self::assertSame('EngineBlock_Test_Saml2_AgentFailure: Agent unavailable', PrivateKeyAgentFailure::describe($failure));
    }

    public function testAnonymousClassNameDoesNotExposeItsSourcePath(): void
    {
        $failure = new class ('Agent unavailable') extends RuntimeException implements PrivateKeyAgentExceptionInterface {
        };
        $description = PrivateKeyAgentFailure::describe($failure);

        self::assertSame('RuntimeException@anonymous: Agent unavailable', $description);
        self::assertStringNotContainsString(__FILE__, $description);
    }
}
