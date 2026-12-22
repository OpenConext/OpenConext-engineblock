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

namespace OpenConext\EngineBlockFunctionalTestingBundle\Features\Support;

use RuntimeException;

final class LogRecordReader
{
    public function __construct(private readonly string $logFile)
    {
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function records(): array
    {
        $lines = is_readable($this->logFile)
            ? file($this->logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)
            : false;

        if ($lines === false) {
            throw new RuntimeException(sprintf('Log file "%s" does not exist or is not readable.', $this->logFile));
        }

        $records = [];

        foreach ($lines as $index => $line) {
            $record = json_decode($line, true);

            if (!is_array($record)) {
                throw new RuntimeException(sprintf('Log record #%d could not be decoded as JSON.', $index));
            }

            if (($record['channel'] ?? '') === 'event') {
                continue;
            }

            $records[] = $record;
        }

        return $records;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loginGrantedRecords(): array
    {
        return array_values(array_filter(
            $this->records(),
            static fn(array $r) => ($r['message'] ?? '') === 'login granted',
        ));
    }
}
