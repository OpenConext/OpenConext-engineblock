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
use OpenConext\EngineBlockFunctionalTestingBundle\Features\Support\LogRecordReader;
use OpenConext\EngineBlockFunctionalTestingBundle\Mock\EntityRegistry;
use RuntimeException;

class LoginGrantedLogContext implements Context
{
    private readonly LogRecordReader $logRecords;

    public function __construct(
        string $logFile,
        private readonly EntityRegistry $mockSpRegistry,
        private readonly EntityRegistry $mockIdpRegistry,
    ) {
        $this->logRecords = new LogRecordReader($logFile);
    }

    /**
     * @Then the login grant log should contain response attribute :label with value :value
     */
    public function theLoginGrantLogShouldContainResponseAttribute(string $label, string $value): void
    {
        $record = $this->theOnlyLoginGrantedRecord();
        $responseAttributes = $record['context']['response_attributes'] ?? [];

        if (!array_key_exists($label, $responseAttributes)) {
            throw new RuntimeException(sprintf(
                'Login grant log has no response_attribute "%s". Available: %s',
                $label,
                implode(', ', array_keys($responseAttributes)),
            ));
        }

        if ($responseAttributes[$label] !== $value) {
            throw new RuntimeException(sprintf(
                'Login grant log response_attribute "%s" expected "%s" but got "%s".',
                $label,
                $value,
                $responseAttributes[$label],
            ));
        }
    }

    /**
     * @Then there should be :count login granted log record(s)
     */
    public function thereShouldBeLoginGrantedLogRecords(string $count): void
    {
        $actual = count($this->logRecords->loginGrantedRecords());

        if ($actual !== (int) $count) {
            throw new RuntimeException(sprintf(
                'Expected %d "login granted" log record(s) in this scenario, found %d.',
                (int) $count,
                $actual,
            ));
        }
    }

    /**
     * @Then every login granted log record should have its own correlation_id
     */
    public function everyLoginGrantedLogRecordShouldHaveItsOwnCorrelationId(): void
    {
        $correlationIds = [];

        foreach ($this->logRecords->loginGrantedRecords() as $record) {
            $correlationId = $record['extra']['correlation_id'] ?? null;

            if ($correlationId === null || $correlationId === '') {
                throw new RuntimeException('A "login granted" log record has no correlation_id.');
            }

            $correlationIds[] = $correlationId;
        }

        if (count($correlationIds) !== count(array_unique($correlationIds))) {
            throw new RuntimeException(sprintf(
                'Expected a distinct correlation_id per "login granted" record, got: %s.',
                implode(', ', $correlationIds),
            ));
        }
    }

    /**
     * @Then the login grant log should be for SP :spName and IdP :idpName
     */
    public function theLoginGrantLogShouldBeForSpAndIdp(string $spName, string $idpName): void
    {
        $this->assertLoginGrantedMatchesFlow(
            $this->theOnlyLoginGrantedRecord(),
            $spName,
            $idpName,
        );
    }

    /**
     * @Then the login grant log should list SP :spName exactly once as proxied SP
     */
    public function theLoginGrantLogShouldListSpExactlyOnceAsProxiedSp(string $spName): void
    {
        $proxied = $this->theOnlyLoginGrantedRecord()['context']['proxied_sp_entity_ids'] ?? [];
        $entityId = $this->mockSpRegistry->get($spName)->entityId();
        $occurrences = count(array_keys($proxied, $entityId, true));

        if ($occurrences !== 1) {
            throw new RuntimeException(sprintf(
                'Expected "%s" exactly once in proxied_sp_entity_ids, found %d in: %s',
                $entityId,
                $occurrences,
                implode(', ', $proxied),
            ));
        }
    }

    /**
     * @Then the login grant log should have user id :userId
     */
    public function theLoginGrantLogShouldHaveUserId(string $userId): void
    {
        $actual = $this->theOnlyLoginGrantedRecord()['context']['user_id'] ?? null;

        if ($actual !== $userId) {
            throw new RuntimeException(sprintf(
                'Login grant log user_id expected "%s" but got "%s".',
                $userId,
                (string) $actual,
            ));
        }
    }

    /**
     * @Then the login grant log with user id :userId should be for SP :spName and IdP :idpName
     */
    public function theLoginGrantLogWithUserIdShouldBeForSpAndIdp(
        string $userId,
        string $spName,
        string $idpName,
    ): void {
        $matching = array_values(array_filter(
            $this->logRecords->loginGrantedRecords(),
            static fn(array $r) => ($r['context']['user_id'] ?? null) === $userId,
        ));

        if (count($matching) !== 1) {
            throw new RuntimeException(sprintf(
                'Expected exactly one "login granted" record for user "%s", found %d.',
                $userId,
                count($matching),
            ));
        }

        $this->assertLoginGrantedMatchesFlow($matching[0], $spName, $idpName);
    }

    /**
     * @param array<string, mixed> $record
     */
    private function assertLoginGrantedMatchesFlow(array $record, string $spName, string $idpName): void
    {
        $expected = [
            'sp_entity_id' => $this->mockSpRegistry->get($spName)->entityId(),
            'idp_entity_id' => $this->mockIdpRegistry->get($idpName)->entityId(),
        ];

        foreach ($expected as $field => $value) {
            $actual = $record['context'][$field] ?? null;

            if ($actual !== $value) {
                throw new RuntimeException(sprintf(
                    'Login grant log %s expected "%s" but got "%s".',
                    $field,
                    $value,
                    (string) $actual,
                ));
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function theOnlyLoginGrantedRecord(): array
    {
        $records = $this->logRecords->loginGrantedRecords();

        if (count($records) !== 1) {
            throw new RuntimeException(sprintf(
                'Expected exactly one "login granted" log record, found %d.',
                count($records),
            ));
        }

        return $records[0];
    }
}
