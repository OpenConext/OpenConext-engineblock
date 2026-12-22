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

namespace OpenConext\EngineBlockBundle\Ci;

use OpenConext\EngineBlockBundle\Pdp\Dto\Request;
use OpenConext\EngineBlockBundle\Pdp\PdpClientInterface;
use OpenConext\EngineBlockBundle\Pdp\PolicyDecision;

/**
 * Wraps the functional-testing PDP double and keeps every request EngineBlock sends to the PDP.
 */
final class RecordingPdpClient implements PdpClientInterface
{
    /** @var list<Request> */
    public array $requests = [];

    public function __construct(private readonly PdpClientInterface $inner)
    {
    }

    public function requestDecisionFor(Request $request): PolicyDecision
    {
        $this->requests[] = $request;

        return $this->inner->requestDecisionFor($request);
    }
}
