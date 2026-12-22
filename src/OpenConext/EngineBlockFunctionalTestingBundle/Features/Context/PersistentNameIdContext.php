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

namespace OpenConext\EngineBlockFunctionalTestingBundle\Features\Context;

use Behat\Behat\Context\Context;
use OpenConext\EngineBlockFunctionalTestingBundle\Features\Support\ReadsSamlResponseFromMink;
use OpenConext\EngineBlockFunctionalTestingBundle\Fixtures\ServiceRegistryFixture;
use OpenConext\EngineBlockFunctionalTestingBundle\Mock\FakeUserDirectory;
use RuntimeException;

class PersistentNameIdContext implements Context
{
    use ReadsSamlResponseFromMink;

    private const NAME_ID = '/samlp:Response/saml:Assertion/saml:Subject/saml:NameID';

    /** @var array<string, string> */
    private array $nameIds = [];

    private bool $persistentNameIdsInUse = false;

    public function __construct(private readonly ServiceRegistryFixture $serviceRegistryFixture)
    {
    }

    /**
     * @BeforeScenario
     */
    public function resetRememberedNameIds(): void
    {
        $this->nameIds = [];
    }

    /**
     * @AfterScenario
     */
    public function removeStoredPersistentNameIds(): void
    {
        if (!$this->persistentNameIdsInUse) {
            return;
        }

        FakeUserDirectory::keepUuidsStable(false);
        $this->serviceRegistryFixture->resetPersistentNameIds();
        $this->persistentNameIdsInUse = false;
    }

    /**
     * @Given no persistent NameIDs have been stored yet
     */
    public function noPersistentNameIdsHaveBeenStoredYet(): void
    {
        $this->persistentNameIdsInUse = true;
        FakeUserDirectory::keepUuidsStable(true);
        $this->serviceRegistryFixture->resetPersistentNameIds();
    }

    /**
     * @Given the stored persistent NameID is replaced by :persistentId
     */
    public function theStoredPersistentNameIdIsReplacedBy(string $persistentId): void
    {
        $this->serviceRegistryFixture->overwritePersistentNameIds($persistentId);
    }

    /**
     * @Then I remember the NameID of the SAML response as :name
     */
    public function iRememberTheNameIdOfTheSamlResponseAs(string $name): void
    {
        $this->nameIds[$name] = $this->nameIdOfResponse();
    }

    /**
     * @Then the remembered NameIDs :first and :second should be different
     */
    public function theRememberedNameIdsShouldBeDifferent(string $first, string $second): void
    {
        $values = [$this->remembered($first), $this->remembered($second)];

        if ($values[0] === $values[1]) {
            throw new RuntimeException(sprintf('Expected different NameIDs, both are "%s".', $values[0]));
        }
    }

    /**
     * @Then there should be :count stored persistent NameID(s)
     */
    public function thereShouldBeStoredPersistentNameIds(string $count): void
    {
        $actual = count($this->serviceRegistryFixture->persistentNameIds());

        if ($actual !== (int) $count) {
            throw new RuntimeException(sprintf('Expected %d stored persistent NameID(s), found %d.', (int) $count, $actual));
        }
    }

    /**
     * @Then the stored persistent NameIDs should be exactly the remembered NameIDs :first and :second
     */
    public function theStoredPersistentNameIdsShouldBeTheRememberedNameIds(string $first, string $second): void
    {
        $stored = $this->serviceRegistryFixture->persistentNameIds();
        $expected = [$this->remembered($first), $this->remembered($second)];
        sort($stored);
        sort($expected);

        if ($stored !== $expected) {
            throw new RuntimeException(sprintf(
                'Stored persistent NameIDs [%s] differ from the NameIDs in the responses [%s].',
                implode(', ', $stored),
                implode(', ', $expected),
            ));
        }
    }

    /**
     * @Then the stored persistent NameID should be the NameID of the SAML response
     */
    public function theStoredPersistentNameIdShouldBeTheNameIdOfTheSamlResponse(): void
    {
        $stored = $this->serviceRegistryFixture->persistentNameIds();

        if ($stored !== [$this->nameIdOfResponse()]) {
            throw new RuntimeException(sprintf(
                'Expected the single stored persistent NameID to be "%s", stored: [%s].',
                $this->nameIdOfResponse(),
                implode(', ', $stored),
            ));
        }
    }

    private function nameIdOfResponse(): string
    {
        return $this->response()->requiredValue(self::NAME_ID);
    }

    private function remembered(string $name): string
    {
        return $this->nameIds[$name] ?? throw new RuntimeException(sprintf('No NameID remembered as "%s".', $name));
    }
}
