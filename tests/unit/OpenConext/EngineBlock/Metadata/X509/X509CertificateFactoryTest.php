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

namespace OpenConext\EngineBlock\Metadata\X509;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

final class X509CertificateFactoryTest extends TestCase
{
    private const SECRET = '-----BEGIN PRIVATE KEY-----not-a-certificate-secret-----END PRIVATE KEY-----';

    public function testInvalidContentIsNotQuotedInTheException(): void
    {
        try {
            (new X509CertificateFactory())->fromString(self::SECRET);
            self::fail('Expected invalid certificate content to be rejected');
        } catch (RuntimeException $exception) {
            self::assertStringNotContainsString('not-a-certificate-secret', $exception->getMessage());
        }
    }

    public function testAFileWithoutACertificateIsReportedByPathOnly(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'eb-cert');
        file_put_contents($file, self::SECRET);

        try {
            (new X509CertificateFactory())->fromFile($file);
            self::fail('Expected invalid certificate file to be rejected');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString($file, $exception->getMessage());
            for ($current = $exception; $current instanceof Throwable; $current = $current->getPrevious()) {
                self::assertStringNotContainsString('not-a-certificate-secret', $current->getMessage());
            }
        } finally {
            unlink($file);
        }
    }
}
