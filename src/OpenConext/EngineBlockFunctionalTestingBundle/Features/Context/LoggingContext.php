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

namespace OpenConext\EngineBlockFunctionalTestingBundle\Features\Context;

use Behat\Behat\Context\Context;
use Behat\Behat\Hook\Scope\BeforeScenarioScope;
use Behat\Gherkin\Node\TableNode;
use DOMDocument;
use OpenConext\EngineBlockFunctionalTestingBundle\Features\Support\LogRecordReader;
use RuntimeException;

class LoggingContext implements Context
{
    private ?MinkContext $minkContext = null;

    private readonly LogRecordReader $logRecords;

    /** @var array<string, string> */
    private array $inResponseTo = [];

    /** @var array<string, string> */
    private array $wayfRequestIds = [];

    public function __construct(private readonly string $logFile)
    {
        $this->logRecords = new LogRecordReader($logFile);
    }

    /**
     * @BeforeScenario
     */
    public function resetLogHandler(BeforeScenarioScope $scope): void
    {
        file_put_contents($this->logFile, '');
        $this->inResponseTo = [];
        $this->wayfRequestIds = [];
        $this->minkContext = $scope->getEnvironment()->getContext(MinkContext::class);
    }

    /**
     * @Then I remember the AuthnRequest ID on the WAYF as :name
     */
    public function iRememberTheAuthnRequestIdOnTheWayfAs(string $name): void
    {
        $field = $this->minkContext->getSession()->getPage()->find('css', 'input[name="ID"]');

        if ($field === null || !$field->getValue()) {
            throw new RuntimeException('The current page has no AuthnRequest ID field, is the WAYF shown?');
        }

        $this->wayfRequestIds[$name] = $field->getValue();
    }

    /**
     * @Then the response remembered as :name should answer the AuthnRequest remembered on the WAYF as the same name
     */
    public function theResponseShouldAnswerTheAuthnRequestRememberedOnTheWayf(string $name): void
    {
        $expected = $this->wayfRequestIds[$name] ?? null;
        $actual = $this->inResponseTo[$name] ?? null;

        if ($expected === null || $actual !== $expected) {
            throw new RuntimeException(sprintf(
                'Expected the response of "%s" to answer AuthnRequest "%s", but it answers "%s".',
                $name,
                (string) $expected,
                (string) $actual,
            ));
        }
    }

    /**
     * @Then I remember the InResponseTo of the SAML response as :name
     */
    public function iRememberTheInResponseToOfTheSamlResponseAs(string $name): void
    {
        $document = new DOMDocument();
        $document->loadXML($this->minkContext->getResponseXml());
        $value = $document->documentElement?->getAttribute('InResponseTo');

        if (!$value) {
            throw new RuntimeException('The SAML response on the current page has no InResponseTo.');
        }

        $this->inResponseTo[$name] = $value;
    }

    /**
     * @Then the remembered InResponseTo values :first and :second should be different IDs of received AuthnRequests
     */
    public function theRememberedInResponseToValuesShouldBeDifferentRequestIds(string $first, string $second): void
    {
        $ids = [$this->inResponseTo[$first] ?? null, $this->inResponseTo[$second] ?? null];

        if (in_array(null, $ids, true) || $ids[0] === $ids[1]) {
            throw new RuntimeException(sprintf(
                'Expected two different remembered InResponseTo values, got: %s.',
                implode(', ', array_map('strval', $ids)),
            ));
        }

        $requests = [];
        foreach ($this->readRecords() as $record) {
            if (isset($record['context']['saml_request'])) {
                $requests[] = $record['context']['saml_request'];
            }
        }

        foreach ($ids as $id) {
            $received = array_filter($requests, static fn(string $xml) => str_contains($xml, 'ID="' . $id . '"'));

            if (count($received) !== 1) {
                throw new RuntimeException(sprintf(
                    'Expected exactly one received AuthnRequest with ID "%s", found %d.',
                    $id,
                    count($received),
                ));
            }
        }
    }

    /**
     * @Then the following log messages should have a correlation_id:
     */
    public function theFollowingLogMessagesShouldHaveACorrelationId(TableNode $table): void
    {
        $records = $this->readRecords();
        $allCorrelationIds = [];

        foreach ($table->getColumnsHash() as $row) {
            $pattern = $row['message'];
            $isRegex = preg_match('/^\/.*\/$/', $pattern) === 1;

            $matched = array_filter(
                $records,
                static fn(array $r) => $isRegex
                    ? preg_match($pattern, $r['message'] ?? '') === 1
                    : ($r['message'] ?? '') === $pattern,
            );

            if (empty($matched)) {
                throw new RuntimeException(sprintf(
                    'No log record matched message %s "%s".',
                    $isRegex ? 'pattern' : 'string',
                    $pattern,
                ));
            }

            foreach ($matched as $record) {
                $correlationId = $record['extra']['correlation_id'] ?? null;

                if ($correlationId === null) {
                    throw new RuntimeException(sprintf(
                        'Log record matching "%s" (channel=%s) has a null correlation_id.',
                        $pattern,
                        $record['channel'] ?? '?',
                    ));
                }

                $allCorrelationIds[] = $correlationId;
            }
        }

        $distinct = array_unique($allCorrelationIds);

        if (count($distinct) > 1) {
            throw new RuntimeException(sprintf(
                'Expected a single correlation_id across all matched log records, but found %d distinct values: %s.',
                count($distinct),
                implode(', ', $distinct),
            ));
        }
    }

    /**
     * @Then the log should contain multiple distinct request_ids
     */
    public function theLogShouldContainMultipleDistinctRequestIds(): void
    {
        $records = $this->readRecords();

        $requestIds = array_unique(array_column(
            array_column($records, 'extra'),
            'request_id',
        ));
        if (count($requestIds) < 2) {
            throw new RuntimeException(sprintf(
                'Expected multiple distinct request_ids in the log, but found only %d: %s.',
                count($requestIds),
                implode(', ', $requestIds),
            ));
        }
    }

    /**
     * @Then I dump the log records
     */
    public function iDumpTheLogRecords(): void
    {
        $records = $this->readRecords();
        $rows = [];
        foreach ($records as $record) {
            $message = $record['message'] ?? '';
            if (mb_strlen($message) > 100) {
                $message = mb_substr($message, 0, 97) . '...';
            }
            $rows[] = sprintf(
                '| %-12s | %-9s | %-100s | %s |',
                $record['channel'] ?? '',
                $record['level_name'] ?? '',
                str_replace('|', '\\|', $message),
                $record['extra']['correlation_id'] ?? 'null',
            );
        }
        echo "\n" . implode("\n", $rows) . "\n";
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function readRecords(): array
    {
        return $this->logRecords->records();
    }
}
