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

namespace OpenConext\EngineBlock\Saml2\Message;

use PHPUnit\Framework\TestCase;
use SimpleSAML\SAML2\Constants;
use SimpleSAML\XMLSchema\Type\BooleanValue;
use SimpleSAML\XMLSchema\Type\IntegerValue;

final class AttributeMapperTest extends TestCase
{
    public function testBooleanValuesRetainTheirTypeAndValue(): void
    {
        $statement = AttributeMapper::toStatement(['flag' => [true, false]], Constants::NAMEFORMAT_UNSPECIFIED, ['flag' => 'xs:boolean']);
        $values = $statement->getAttributes()[0]->getAttributeValues();

        foreach ([true, false] as $index => $expected) {
            $value = $values[$index]->getValue();
            self::assertInstanceOf(BooleanValue::class, $value);
            self::assertSame($expected, $value->toBoolean());
        }
    }

    public function testSparseTypeKeysFollowTheOrderOfTheValues(): void
    {
        $statement = AttributeMapper::toStatement(
            ['numbers' => [2 => '7', 8 => '42']],
            Constants::NAMEFORMAT_UNSPECIFIED,
            ['numbers' => [4 => 'xs:integer', 9 => 'xs:integer']]
        );
        [$first, $second] = $statement->getAttributes()[0]->getAttributeValues();
        self::assertInstanceOf(IntegerValue::class, $first->getValue());
        self::assertSame('7', $first->getValue()->getValue());
        self::assertInstanceOf(IntegerValue::class, $second->getValue());
        self::assertSame('42', $second->getValue()->getValue());
    }
}
