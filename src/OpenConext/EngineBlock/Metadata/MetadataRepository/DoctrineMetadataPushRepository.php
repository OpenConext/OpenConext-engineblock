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

namespace OpenConext\EngineBlock\Metadata\MetadataRepository;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Statement;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\ClassMetadata;
use OpenConext\EngineBlock\Metadata\Entity\AbstractRole;
use OpenConext\EngineBlock\Metadata\Entity\AbstractRoleEb5;
use OpenConext\EngineBlock\Metadata\Entity\IdentityProvider;
use OpenConext\EngineBlock\Metadata\Entity\IdentityProviderEb5;
use OpenConext\EngineBlock\Metadata\Entity\ServiceProvider;
use OpenConext\EngineBlock\Metadata\Entity\ServiceProviderEb5;
use RuntimeException;

/**
 * // TODO: Remove this code after sso_provider_roles_eb5 has been phased out
 * @SuppressWarnings("CouplingBetweenObjects")
 */
class DoctrineMetadataPushRepository
{
    /**
     * @var Connection
     */
    private $connection;

    /**
     * @var ClassMetadata
     */
    private $spMetadata;

    /**
     * @var ClassMetadata
     */
    private $idpMetadata;

    /**
     * @Deprecated
     * @var ClassMetadata
     */
    private $spMetadataDeprecated;

    /**
     * @Deprecated
     * @var ClassMetadata
     */
    private $idpMetadataDeprecated;

    const FIELD_VALUE = 0;
    const FIELD_TYPE = 1;

    public function __construct(
        EntityManager $entityManager,
    ) {
        $this->connection = $entityManager->getConnection();

        $this->spMetadata = $entityManager->getClassMetadata(ServiceProvider::class);
        $this->idpMetadata = $entityManager->getClassMetadata(IdentityProvider::class);

        // TODO: Remove this code after sso_provider_roles_eb5 has been phased out
        $this->spMetadataDeprecated = $entityManager->getClassMetadata(ServiceProviderEb5::class);
        $this->idpMetadataDeprecated = $entityManager->getClassMetadata(IdentityProviderEb5::class);
    }

    /**
     * Synchronize the database with the provided roles.
     *
     * Any roles (idp or sp) already existing the database are updated. New
     * roles are created. All identity- or service providers in the database
     * which are NOT in the provided roles are deleted at the end of the
     * synchronization process.
     *
     * This method is optimised in order to prevent running into memory limits.
     * Therefore it doesn't use the ORM layer and only the DBAL layer is used.
     * The entity manager is only used to get the metadata of the entities.
     *
     * @param AbstractRole[] $roles
     * @return SynchronizationResult
     * @throws \Exception
     */
    public function synchronize(array $roles, array $rolesEb5): SynchronizationResult
    {
        $result = new SynchronizationResult();
        $this->connection->transactional(function () use ($roles, $rolesEb5, $result): void {
            // TODO: Remove this code after sso_provider_roles_eb5 has been phased out
            $this->synchronizeOldTable($rolesEb5);

            $idpsToBeRemoved = $this->findAllRoleEntityIds($this->idpMetadata);
            $spsToBeRemoved = $this->findAllRoleEntityIds($this->spMetadata);

            foreach ($roles as $roleKey => $role) {
                if ($role instanceof IdentityProvider) {
                    // Does the IDP already exist in the database?
                    $index = array_search($role->entityId, $idpsToBeRemoved);

                    if ($index === false) {
                        // The IDP is new: create it.
                        $this->insertRole($role, $this->idpMetadata);
                        $result->createdIdentityProviders[] = $role->entityId;
                    } else {
                        // Remove from the list of entity ids so it won't get deleted later on.
                        unset($idpsToBeRemoved[$index]);

                        // The IDP already exists: update it.
                        $role->id = $index;
                        $this->updateRole($role, $this->idpMetadata);
                        $result->updatedIdentityProviders[] = $role->entityId;
                    }
                    unset($roles[$roleKey]);
                    continue;
                }

                if ($role instanceof ServiceProvider) {
                    // Does the SP already exist in the database?
                    $index = array_search($role->entityId, $spsToBeRemoved);
                    if ($index === false) {
                        // The SP is new: create it.
                        $this->insertRole($role, $this->spMetadata);
                        $result->createdServiceProviders[] = $role->entityId;
                    } else {
                        // Remove from the list of entity ids so it won't get deleted later on.
                        unset($spsToBeRemoved[$index]);

                        // The SP already exists: update it.
                        $role->id = $index;
                        $this->updateRole($role, $this->spMetadata);
                        $result->updatedServiceProviders[] = $role->entityId;
                    }
                    unset($roles[$roleKey]);
                    continue;
                }

                throw new RuntimeException(
                    sprintf('Unsupported role provided to synchronization: "%s"', var_export($role, true))
                );
            }

            if ($idpsToBeRemoved) {
                $this->deleteRolesByIds(array_keys($idpsToBeRemoved), $this->idpMetadata);
                $result->removedIdentityProviders = array_values($idpsToBeRemoved);
            }

            if ($spsToBeRemoved) {
                $this->deleteRolesByIds(array_keys($spsToBeRemoved), $this->spMetadata);
                $result->removedServiceProviders = array_values($spsToBeRemoved);
            }
        });

        return $result;
    }

    private function insertRole(AbstractRole|AbstractRoleEb5 $role, ClassMetadata $metadata): void
    {
        // TODO: Remove this code after sso_provider_roles_eb5 has been phased out
        $tableName = AbstractRole::TABLE_NAME;
        if ($metadata === $this->idpMetadataDeprecated || $metadata === $this->spMetadataDeprecated) {
            $tableName = AbstractRoleEb5::TABLE_NAME;
        }
        $query = $this->connection->createQueryBuilder()
            ->insert($tableName);

        $normalized = $this->addInsertQueryParameters($role, $query, $metadata);
        $stmt = $this->connection->prepare($query->getSQL());
        $this->bindParameters($normalized, $stmt);
        $stmt->executeQuery();
    }

    private function updateRole(AbstractRole|AbstractRoleEb5 $role, ClassMetadata $metadata): void
    {
        // TODO: Remove this code after sso_provider_roles_eb5 has been phased out
        $tableName = AbstractRole::TABLE_NAME;
        if ($metadata === $this->idpMetadataDeprecated || $metadata === $this->spMetadataDeprecated) {
            $tableName = AbstractRoleEb5::TABLE_NAME;
        }

        $query = $this->connection->createQueryBuilder()
            ->update($tableName);
        $normalized = $this->addUpdateQueryParameters($role, $query, $metadata);

        $stmt = $this->connection->prepare($query->getSQL());
        $this->bindParameters($normalized, $stmt);
        $stmt->executeQuery();
    }

    private function deleteRolesByIds(array $roles, ClassMetadata $metadata): int|string
    {
        // TODO: Remove this code after sso_provider_roles_eb5 has been phased out
        $tableName = AbstractRole::TABLE_NAME;
        if ($metadata === $this->idpMetadataDeprecated || $metadata === $this->spMetadataDeprecated) {
            $tableName = AbstractRoleEb5::TABLE_NAME;
        }

        $query = $this->connection->createQueryBuilder()
            ->delete($tableName)
            ->where('id IN (:ids)')
            ->setParameter('ids', $roles, ArrayParameterType::INTEGER);

        $this->addDiscriminatorQuery($query, $metadata);

        $result = $query->executeStatement();
        return $result;
    }

    private function findAllRoleEntityIds(ClassMetadata $metadata): array|null
    {
        // TODO: Remove this code after sso_provider_roles_eb5 has been phased out
        $tableName = AbstractRole::TABLE_NAME;
        if ($metadata === $this->idpMetadataDeprecated || $metadata === $this->spMetadataDeprecated) {
            $tableName = AbstractRoleEb5::TABLE_NAME;
        }

        $query = $this->connection->createQueryBuilder()
            ->select('id, entity_id')
            ->from($tableName);

        assert($query instanceof QueryBuilder);
        $this->addDiscriminatorQuery($query, $metadata);

        $result = $query->executeQuery();

        $results = [];
        foreach ($result->fetchAllAssociative() as $record) {
            $results[$record['id']] = $record['entity_id'];
        }

        return $results;
    }

    private function addInsertQueryParameters(AbstractRole|AbstractRoleEb5 $role, QueryBuilder $query, ClassMetadata $metadata): array
    {
        $normalized = $this->normalizeData($role, $metadata);
        foreach (array_keys($normalized) as $id) {
            $query->setValue($id, ":$id");
        }
        return $normalized;
    }

    private function addUpdateQueryParameters(AbstractRole|AbstractRoleEb5 $role, QueryBuilder $query, ClassMetadata $metadata): array
    {
        $normalized = $this->normalizeData($role, $metadata);
        foreach (array_keys($normalized) as $id) {
            $query->set($id, ":$id");
        }
        $query->where('entity_id = :entity_id');

        $this->addDiscriminatorQuery($query, $metadata);

        return $normalized;
    }

    private function bindParameters($normalized, Statement $statement): void
    {
        foreach ($normalized as $id => $value) {
            $statement->bindValue($id, $value[self::FIELD_VALUE], $value[self::FIELD_TYPE]);
        }
    }

    private function addDiscriminatorQuery(QueryBuilder $queryBuilder, ClassMetadata $metadata): void
    {
        $queryBuilder->andWhere(sprintf('%s = :%s', $metadata->discriminatorColumn->fieldName, $metadata->discriminatorColumn->name))
            ->setParameter($metadata->discriminatorColumn->name, $metadata->discriminatorValue, $metadata->discriminatorColumn->type);
    }

    private function normalizeData(AbstractRole|AbstractRoleEb5 $role, ClassMetadata $metadata): array
    {
        $result = [];
        foreach ($metadata->fieldMappings as $id => $columnInfo) {
            $result[$columnInfo->columnName] = [
                self::FIELD_VALUE => $metadata->propertyAccessors[$id]->getValue($role),
                self::FIELD_TYPE => $columnInfo->type,
            ];
        }

        // The primary id field is autogenerated and should not be added to the SQL statement.
        unset($result["id"]);

        $result[$metadata->discriminatorColumn->name] = [
            self::FIELD_VALUE => $metadata->discriminatorValue,
            self::FIELD_TYPE => $metadata->discriminatorColumn->type,
        ];

        return $result;
    }

    /**
     * TODO: Remove this code after sso_provider_roles_eb5 has been phased out
     *
     * @param array $rolesEb5
     * @return SynchronizationResult
     * @throws \Throwable
     */
    public function synchronizeOldTable(array $rolesEb5): SynchronizationResult
    {
        $result = new SynchronizationResult();
        $this->connection->transactional(function () use ($rolesEb5, $result): void {
            $idpsToBeRemoved = $this->findAllRoleEntityIds($this->idpMetadataDeprecated);
            $spsToBeRemoved = $this->findAllRoleEntityIds($this->spMetadataDeprecated);

            foreach ($rolesEb5 as $roleKey => $role) {
                if ($role instanceof IdentityProviderEb5) {
                    // Does the IDP already exist in the database?
                    $index = array_search($role->entityId, $idpsToBeRemoved);

                    if ($index === false) {
                        // The IDP is new: create it.
                        $this->insertRole($role, $this->idpMetadataDeprecated);
                        $result->createdIdentityProviders[] = $role->entityId;
                    } else {
                        // Remove from the list of entity ids so it won't get deleted later on.
                        unset($idpsToBeRemoved[$index]);

                        // The IDP already exists: update it.
                        $role->id = $index;
                        $this->updateRole($role, $this->idpMetadataDeprecated);
                        $result->updatedIdentityProviders[] = $role->entityId;
                    }
                    unset($rolesEb5[$roleKey]);
                    continue;
                }

                if ($role instanceof ServiceProviderEb5) {
                    // Does the SP already exist in the database?
                    $index = array_search($role->entityId, $spsToBeRemoved);
                    if ($index === false) {
                        // The SP is new: create it.
                        $this->insertRole($role, $this->spMetadataDeprecated);
                        $result->createdServiceProviders[] = $role->entityId;
                    } else {
                        // Remove from the list of entity ids so it won't get deleted later on.
                        unset($spsToBeRemoved[$index]);

                        // The SP already exists: update it.
                        $role->id = $index;
                        $this->updateRole($role, $this->spMetadataDeprecated);
                        $result->updatedServiceProviders[] = $role->entityId;
                    }
                    unset($rolesEb5[$roleKey]);
                    continue;
                }

                throw new RuntimeException(
                    sprintf('Unsupported role provided to synchronization: "%s"', var_export($role, true))
                );
            }

            if ($idpsToBeRemoved) {
                $this->deleteRolesByIds(array_values($idpsToBeRemoved), $this->idpMetadataDeprecated);
                $result->removedIdentityProviders = array_values($idpsToBeRemoved);
            }

            if ($spsToBeRemoved) {
                $this->deleteRolesByIds(array_values($spsToBeRemoved), $this->spMetadataDeprecated);
                $result->removedServiceProviders = array_values($spsToBeRemoved);
            }
        });
        return $result;
    }
}
