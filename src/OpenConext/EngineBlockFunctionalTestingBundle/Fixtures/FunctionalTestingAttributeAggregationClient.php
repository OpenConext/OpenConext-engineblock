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

namespace OpenConext\EngineBlockFunctionalTestingBundle\Fixtures;

use InvalidArgumentException;
use OpenConext\EngineBlock\Http\Exception\HttpException;
use OpenConext\EngineBlockBundle\AttributeAggregation\AttributeAggregationClientInterface;
use OpenConext\EngineBlockBundle\AttributeAggregation\Dto\AttributeRule;
use OpenConext\EngineBlockBundle\AttributeAggregation\Dto\Request;
use OpenConext\EngineBlockBundle\AttributeAggregation\Dto\Response;
use OpenConext\EngineBlockFunctionalTestingBundle\Fixtures\DataStore\AbstractDataStore;

final class FunctionalTestingAttributeAggregationClient implements AttributeAggregationClientInterface
{
    private const UNREACHABLE = 'Unreachable';

    /**
     * @var AbstractDataStore
     */
    private $dataStore;

    public function __construct(AbstractDataStore $dataStore)
    {
        $this->dataStore = $dataStore;
    }

    /**
     * @param Request $request
     * @return Response
     */
    public function aggregate(Request $request)
    {
        $attributes = $this->dataStore->load();

        if ($attributes === self::UNREACHABLE) {
            throw new HttpException('The attribute aggregator test double is configured to be unreachable');
        }

        foreach ($attributes as $attribute) {
            if (empty($request->rules)) {
                throw new InvalidArgumentException(
                    sprintf('Expecting an ARP rule for "%s", but no rules found.', $attribute['name'])
                );
            }

            if (!$this->hasRuleForAttribute($request->rules, $attribute['name'], $attribute['source'])) {
                throw new InvalidArgumentException(
                    sprintf('Expectation failed in AA client mock: expecting ARP rule for "%s"', $attribute['name'])
                );
            }
        }

        return Response::fromData($attributes);
    }

    /**
     * @param array $rules ARP rules
     * @param string $name
     * @param string $source
     * @return bool
     */
    private function hasRuleForAttribute(array $rules, $name, $source)
    {
        return array_any($rules, fn($rule) => $this->ruleMatchesAttribute($rule, $name, $source));
    }

    /**
     * @param AttributeRule $rule
     * @param string $name
     * @param string $source
     * @return bool
     */
    private function ruleMatchesAttribute(AttributeRule $rule, $name, $source)
    {
        return ($rule->name === $name) &&
               ($rule->source === $source);
    }

    /**
     * Configure the client mock to return no attributes.
     */
    public function returnsNothing()
    {
        $this->dataStore->save([]);
    }

    public function becomeUnreachable()
    {
        $this->dataStore->save(self::UNREACHABLE);
    }

    /**
     * Configure the client mock to return a speficic attribute.
     *
     * @param string $name
     * @param array $values
     * @param string $source
     */
    public function returnsAttribute($name, array $values, $source)
    {
        $attributes = $this->dataStore->load();
        if (is_null($attributes)) {
            $attributes = [];
        }

        $attributes[] = [
            'name'   => $name,
            'values' => $values,
            'source' => $source,
        ];

        $this->dataStore->save($attributes);
    }
}
