<?php

/**
 * Copyright 2025 SURFnet B.V.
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

namespace OpenConext\EngineBlockBundle\Sbs;

use OpenConext\EngineBlockBundle\Exception\InvalidSbsResponseException;

class AttributesResponse
{
    /**
     * @var array
     */
    public $attributes;

    public static function fromData(array $jsonData) : AttributesResponse
    {
        if (($jsonData['msg'] ?? null) !== Msg::Authorized->value) {
            throw new InvalidSbsResponseException('Expected msg "authorized" in the SBS attributes response');
        }
        if (!isset($jsonData['attributes'])) {
            throw new InvalidSbsResponseException('Key: Attributes was not found in the SBS attributes response');
        }
        if (!is_array($jsonData['attributes'])) {
            throw new InvalidSbsResponseException('Key: Attributes was not an array in the SBS attributes response');
        }

        $response = new self;
        $response->attributes = $jsonData['attributes'];

        return $response;
    }
}
