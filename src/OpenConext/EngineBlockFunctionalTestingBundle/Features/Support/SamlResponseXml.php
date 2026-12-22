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

use DOMDocument;
use DOMXPath;
use RuntimeException;

final class SamlResponseXml
{
    private readonly DOMXPath $xpath;

    public function __construct(string $xml)
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadXML($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (!$loaded) {
            throw new RuntimeException('The current page does not contain a SAML response in XML.');
        }

        $this->xpath = new DOMXPath($document);
        $this->xpath->registerNamespace('samlp', 'urn:oasis:names:tc:SAML:2.0:protocol');
        $this->xpath->registerNamespace('saml', 'urn:oasis:names:tc:SAML:2.0:assertion');
    }

    public function value(string $expression): ?string
    {
        $nodes = $this->xpath->query($expression);

        if ($nodes === false || $nodes->length === 0) {
            return null;
        }

        return $nodes->item(0)->nodeValue;
    }

    public function requiredValue(string $expression): string
    {
        $value = $this->value($expression);

        if ($value === null) {
            throw new RuntimeException(sprintf('The SAML response has nothing at "%s".', $expression));
        }

        return $value;
    }

    public function count(string $expression): int
    {
        $nodes = $this->xpath->query($expression);

        return $nodes === false ? 0 : $nodes->length;
    }
}
