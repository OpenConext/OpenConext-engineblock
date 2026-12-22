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

namespace OpenConext\EngineBlockBundle\Tests;

use Doctrine\DBAL\Connection;
use EngineBlock_ApplicationSingleton;
use EngineBlock_Application_DiContainer;
use EngineBlock_Saml2_AuthnRequestAnnotationDecorator;
use EngineBlock_Saml2_NameIdResolver;
use EngineBlock_Saml2_ResponseAnnotationDecorator;
use OpenConext\EngineBlock\Metadata\Entity\ServiceProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;
use ReflectionProperty;
use SAML2\AuthnRequest;
use SAML2\Constants;
use SAML2\Response;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class NameIdResolverPersistenceTest extends KernelTestCase
{
    private const SEEDED_PERSISTENT_ID = 'feedfacefeedfacefeedfacefeedfacefeedface';

    /** @var string[] */
    private array $userUuids = [];

    /** @var string[] */
    private array $spUuids = [];

    private mixed $originalDiContainer = null;

    protected function setUp(): void
    {
        self::bootKernel();

        $application = EngineBlock_ApplicationSingleton::getInstance();
        $this->originalDiContainer = $application->getDiContainer();
        $this->setLegacyDiContainer(new EngineBlock_Application_DiContainer(self::$kernel->getContainer()));
    }

    protected function tearDown(): void
    {
        $this->setLegacyDiContainer($this->originalDiContainer);

        if (self::$booted) {
            $conn = $this->connection();
            foreach ($this->userUuids as $uuid) {
                $conn->executeStatement('DELETE FROM saml_persistent_id WHERE user_uuid = ?', [$uuid]);
                $conn->executeStatement('DELETE FROM user WHERE uuid = ?', [$uuid]);
            }
            foreach ($this->spUuids as $uuid) {
                $conn->executeStatement('DELETE FROM saml_persistent_id WHERE service_provider_uuid = ?', [$uuid]);
                $conn->executeStatement('DELETE FROM service_provider_uuid WHERE uuid = ?', [$uuid]);
            }
        }

        parent::tearDown();
        restore_exception_handler();
    }

    #[Group('NameIdResolver')]
    #[Test]
    public function the_resolver_and_the_fixture_use_the_same_database_and_user_directory(): void
    {
        $collabPersonId = $this->newCollabPersonId();
        $userUuid = $this->insertUser($collabPersonId);

        $diContainer = EngineBlock_ApplicationSingleton::getInstance()->getDiContainer();
        $resolverConnection = $diContainer->getDatabaseConnectionFactory()->create();

        $this->assertSame($this->connection()->getDatabase(), $resolverConnection->getDatabase());
        $this->assertSame(
            $userUuid,
            $diContainer->getUserDirectory()->findUserBy($collabPersonId)->getCollabPersonUuid()->getUuid()
        );
    }

    #[Group('NameIdResolver')]
    #[Test]
    public function an_existing_persistent_id_is_returned_unchanged_by_a_fresh_resolver(): void
    {
        $userU = $this->newCollabPersonId();
        $userV = $this->newCollabPersonId();
        $userUuidU = $this->insertUser($userU);
        $this->insertUser($userV);
        $spA = $this->newServiceProvider();
        $spB = $this->newServiceProvider();
        $spUuidA = $this->insertServiceProvider($spA->entityId);
        $this->insertServiceProvider($spB->entityId);

        $this->insertPersistentId(self::SEEDED_PERSISTENT_ID, $userUuidU, $spUuidA);
        $this->assertNotSame(
            sha1(EngineBlock_Saml2_NameIdResolver::PERSISTENT_NAMEID_SALT . $userUuidU . $spUuidA),
            self::SEEDED_PERSISTENT_ID
        );

        $first = $this->resolveWithFreshResolver($spA, $userU);
        $second = $this->resolveWithFreshResolver($spA, $userU);

        $this->assertSame(self::SEEDED_PERSISTENT_ID, $first->getValue());
        $this->assertSame(Constants::NAMEID_PERSISTENT, $first->getFormat());
        $this->assertSame(self::SEEDED_PERSISTENT_ID, $second->getValue());
        $this->assertSame(Constants::NAMEID_PERSISTENT, $second->getFormat());
        $this->assertSame(1, $this->persistentIdRowsFor($userUuidU, $spUuidA));
        $this->assertSame(
            self::SEEDED_PERSISTENT_ID,
            $this->connection()->fetchOne(
                'SELECT persistent_id FROM saml_persistent_id WHERE user_uuid = ? AND service_provider_uuid = ?',
                [$userUuidU, $spUuidA]
            )
        );
    }

    #[Group('NameIdResolver')]
    #[Test]
    public function other_user_and_sp_pairs_get_their_own_stable_persistent_id(): void
    {
        $userU = $this->newCollabPersonId();
        $userV = $this->newCollabPersonId();
        $userUuidU = $this->insertUser($userU);
        $userUuidV = $this->insertUser($userV);
        $spA = $this->newServiceProvider();
        $spB = $this->newServiceProvider();
        $spUuidA = $this->insertServiceProvider($spA->entityId);
        $spUuidB = $this->insertServiceProvider($spB->entityId);
        $this->insertPersistentId(self::SEEDED_PERSISTENT_ID, $userUuidU, $spUuidA);

        $uOnB = $this->resolveWithFreshResolver($spB, $userU);
        $vOnA = $this->resolveWithFreshResolver($spA, $userV);

        $this->assertNotSame(self::SEEDED_PERSISTENT_ID, $uOnB->getValue());
        $this->assertNotSame(self::SEEDED_PERSISTENT_ID, $vOnA->getValue());
        $this->assertNotSame($uOnB->getValue(), $vOnA->getValue());
        $this->assertSame(Constants::NAMEID_PERSISTENT, $uOnB->getFormat());
        $this->assertSame(Constants::NAMEID_PERSISTENT, $vOnA->getFormat());

        $this->assertSame($uOnB->getValue(), $this->resolveWithFreshResolver($spB, $userU)->getValue());
        $this->assertSame($vOnA->getValue(), $this->resolveWithFreshResolver($spA, $userV)->getValue());
        $this->assertSame(1, $this->persistentIdRowsFor($userUuidU, $spUuidB));
        $this->assertSame(1, $this->persistentIdRowsFor($userUuidV, $spUuidA));
        $this->assertSame(1, $this->persistentIdRowsFor($userUuidU, $spUuidA));
        $this->assertSame(
            self::SEEDED_PERSISTENT_ID,
            $this->resolveWithFreshResolver($spA, $userU)->getValue()
        );
    }

    private function setLegacyDiContainer(mixed $diContainer): void
    {
        (new ReflectionProperty(EngineBlock_ApplicationSingleton::class, '_diContainer'))
            ->setValue(EngineBlock_ApplicationSingleton::getInstance(), $diContainer);
    }

    private function resolveWithFreshResolver(ServiceProvider $sp, string $collabPersonId): \SAML2\XML\saml\NameID
    {
        $response = new EngineBlock_Saml2_ResponseAnnotationDecorator(new Response());
        $response->setIntendedNameId($collabPersonId);

        return (new EngineBlock_Saml2_NameIdResolver(new NullLogger()))->resolve(
            new EngineBlock_Saml2_AuthnRequestAnnotationDecorator(new AuthnRequest()),
            $response,
            $sp,
            $collabPersonId
        );
    }

    private function newServiceProvider(): ServiceProvider
    {
        $sp = new ServiceProvider('https://sp-' . uniqid('', true) . '.example.com/metadata');
        $sp->nameIdFormat = Constants::NAMEID_PERSISTENT;

        return $sp;
    }

    private function newCollabPersonId(): string
    {
        return 'urn:collab:person:example.edu:' . uniqid('', true);
    }

    private function insertUser(string $collabPersonId): string
    {
        $uuid = Uuid::uuid4()->toString();
        $this->connection()->insert('user', ['collab_person_id' => $collabPersonId, 'uuid' => $uuid]);
        $this->userUuids[] = $uuid;

        return $uuid;
    }

    private function insertServiceProvider(string $entityId): string
    {
        $uuid = Uuid::uuid4()->toString();
        $this->connection()->insert(
            'service_provider_uuid',
            ['uuid' => $uuid, 'service_provider_entity_id' => $entityId]
        );
        $this->spUuids[] = $uuid;

        return $uuid;
    }

    private function insertPersistentId(string $persistentId, string $userUuid, string $spUuid): void
    {
        $this->connection()->insert(
            'saml_persistent_id',
            ['persistent_id' => $persistentId, 'user_uuid' => $userUuid, 'service_provider_uuid' => $spUuid]
        );
    }

    private function persistentIdRowsFor(string $userUuid, string $spUuid): int
    {
        return (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM saml_persistent_id WHERE user_uuid = ? AND service_provider_uuid = ?',
            [$userUuid, $spUuid]
        );
    }

    private function connection(): Connection
    {
        return self::getContainer()->get('doctrine')->getConnection();
    }
}
