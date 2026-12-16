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

namespace OpenConext\EngineBlockBundle\Tests;

use Doctrine\DBAL\Query\QueryBuilder;
use Exception;
use OpenConext\EngineBlock\Metadata\Entity\AbstractRole;
use OpenConext\EngineBlock\Metadata\Entity\AbstractRoleEb5;
use OpenConext\EngineBlock\Metadata\Entity\IdentityProvider;
use OpenConext\EngineBlock\Metadata\Entity\ServiceProvider;
use OpenConext\EngineBlock\Metadata\StepupConnections;
use OpenConext\EngineBlockBundle\Configuration\FeatureConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;

class ConnectionsControllerTest extends FunctionalWebTestCase
{
    protected function tearDown(): void
    {
        $this->clearMetadataFixtures();
        parent::tearDown();
    }


    #[Group('Api')]
    #[Group('Connections')]
    #[Group('MetadataPush')]
    #[Test]
    public function authentication_is_required_for_pushing_metadata()
    {
        $unauthenticatedClient = static::createClient();
        $unauthenticatedClient->request('POST', 'https://engine-api.dev.openconext.local/api/connections');
        $this->assertStatusCode(Response::HTTP_UNAUTHORIZED, $unauthenticatedClient);
    }

    /**
     *
     * @param string $invalidHttpMethod
     */
    #[DataProvider('invalidHttpMethodProvider')]
    #[Group('Api')]
    #[Group('Connections')]
    #[Group('MetadataPush')]
    #[Test]
    public function only_post_requests_are_allowed_when_pushing_metadata($invalidHttpMethod)
    {
        $client = $this->createAuthorizedClient();

        $client->request($invalidHttpMethod, 'https://engine-api.dev.openconext.local/api/connections');
        $this->assertStatusCode(Response::HTTP_METHOD_NOT_ALLOWED, $client);

        $isContentTypeJson =  $client->getResponse()->headers->contains('Content-Type', 'application/json');
        $this->assertTrue($isContentTypeJson, 'Response should have Content-Type: application/json header');
    }

    #[Group('Api')]
    #[Group('Connections')]
    #[Group('MetadataPush')]
    #[Group('FeatureToggle')]
    #[Test]
    public function cannot_push_metadata_if_feature_is_disabled()
    {
        $client = $this->createAuthorizedClient();

        $this->disableMetadataPushApiFeatureFor($client);

        $client->request('POST', 'https://engine-api.dev.openconext.local/api/connections');
        $this->assertStatusCode(Response::HTTP_NOT_FOUND, $client);

        $isContentTypeJson =  $client->getResponse()->headers->contains('Content-Type', 'application/json');
        $this->assertTrue($isContentTypeJson, 'Response should have Content-Type: application/json header');
    }

    #[Group('Api')]
    #[Group('Connections')]
    #[Group('MetadataPush')]
    #[Test]
    public function cannot_push_metadata_if_user_does_not_have_manage_role()
    {
        $client = static::createClient();
        $client->setServerParameters([
            'PHP_AUTH_USER' => 'no_roles',
            'PHP_AUTH_PW' => 'no_roles',
        ]);

        $client->request('POST', 'https://engine-api.dev.openconext.local/api/connections');
        $this->assertStatusCode(Response::HTTP_FORBIDDEN, $client);

        $isContentTypeJson =  $client->getResponse()->headers->contains('Content-Type', 'application/json');
        $this->assertTrue($isContentTypeJson, 'Response should have Content-Type: application/json header');
    }

    /**
     *
     * @param string $invalidJsonPayload
     */
    #[DataProvider('invalidJsonPayloadProvider')]
    #[Group('Api')]
    #[Group('Connections')]
    #[Group('MetadataPush')]
    #[Test]
    public function cannot_push_invalid_content_to_the_metadata_push_api($invalidJsonPayload)
    {
        $client = $this->createAuthorizedClient();

        $client->request(
            'POST',
            'https://engine-api.dev.openconext.local/api/connections',
            [],
            [],
            [],
            $invalidJsonPayload
        );
        $this->assertStatusCode(Response::HTTP_BAD_REQUEST, $client);

        $isContentTypeJson =  $client->getResponse()->headers->contains('Content-Type', 'application/json');
        $this->assertTrue($isContentTypeJson, 'Response should have Content-Type: application/json header');
    }

    #[Group('Api')]
    #[Group('Connections')]
    #[Group('MetadataPush')]
    #[Test]
    public function pushing_data_to_engineblock_should_succeed()
    {
        $client = $this->createAuthorizedClient();

        foreach ($this->validConnectionsData() as $step) {
            $payload = $this->createJsonData($step);

            $client->request(
                'POST',
                'https://engine-api.dev.openconext.local/api/connections',
                [],
                [],
                [],
                $payload
            );
            $this->assertStatusCode(Response::HTTP_OK, $client);

            // check content type
            $isContentTypeJson = $client->getResponse()->headers->contains('Content-Type', 'application/json');
            $this->assertTrue($isContentTypeJson, 'Response should have Content-Type: application/json header');

            // check response status
            $body = $client->getResponse()->getContent();
            $result = json_decode($body, true);
            $this->assertTrue($result['success']);

            // validate data
            $metadata = $this->getStoredMetadata();
            $this->assertNotEmpty($metadata);

            foreach ($step as $role) {
                $this->assertArrayHasKey($role['entityId'], $metadata);

                $data = $metadata[$role['entityId']];
                $this->assertSame($role['entityId'], $data->entityId);
                $this->assertSame($role['name'], $data->nameEn);

                switch ($role['type']) {
                    case 'saml20-idp':
                        $this->assertInstanceOf(IdentityProvider::class, $data);
                        break;
                    case 'saml20-sp':
                        $this->assertInstanceOf(ServiceProvider::class, $data);
                        break;
                    default:
                        throw new Exception('Unknown role type encountered');
                }

                unset($metadata[$role['entityId']]);
            }

            $this->assertEmpty($metadata);

            // TODO: Remove this code after sso_provider_roles_eb5 has been phased out
            $expectedEntityIds = array_column($step, 'entityId');
            sort($expectedEntityIds);
            $this->assertSame($expectedEntityIds, $this->getStoredEb5EntityIds());
        }
    }


    #[Group('Api')]
    #[Group('Connections')]
    #[Group('MetadataPush')]
    #[Test]
    public function pushing_data_with_coins_to_engineblock_should_succeed()
    {
        $client = $this->createAuthorizedClient();

        foreach ($this->validConnectionsWithCoinsData() as $connection) {
            $payload = $this->createJsonData([$connection]);

            $client->request(
                'POST',
                'https://engine-api.dev.openconext.local/api/connections',
                [],
                [],
                [],
                $payload
            );
            $this->assertStatusCode(Response::HTTP_OK, $client);

            // check content type
            $isContentTypeJson = $client->getResponse()->headers->contains('Content-Type', 'application/json');
            $this->assertTrue($isContentTypeJson, 'Response should have Content-Type: application/json header');

            // check response status
            $body = $client->getResponse()->getContent();
            $result = json_decode($body, true);
            $this->assertTrue($result['success']);

            // validate data
            $metadata = $this->getStoredMetadata();

            $this->assertArrayHasKey($connection['entityId'], $metadata);

            $data = $metadata[$connection['entityId']];
            $this->assertSame($connection['entityId'], $data->entityId);

            // validate coins
            foreach ($connection['expected-coins'] as $key => $value) {
                $this->assertSame($value, $data->getCoins()->$key(), "Coin value for '{$key}' expected to be '{$value}' but unexpected '{$data->getCoins()->$key()}' encountered.");
            }
        }
    }

    #[Group('Api')]
    #[Group('Connections')]
    #[Group('MetadataPush')]
    #[Test]
    public function pushing_manage_sfo_data_should_succeed()
    {
        $client = $this->createAuthorizedClient();

        $payload = '{"connections" : {
            "2d96e27a-76cf-4ca2-ac70-ece5d4c49523": {
                "metadata": {
                    "coin": {
                        "stepup": {
                            "allow_no_token": "1",
                            "requireloa": "http://test.openconext.nl/assurance/loa2"
                        }
                    }
                },
                "name": "default-sp",
                "state": "prodaccepted",
                "type": "saml20-sp"
            },
            "2d96e27a-76cf-4ca2-ac70-ece5d4c49524": {
                "stepup_connections": [
                    {
                      "name": "https://serviceregistry.test2.openconext.nl/simplesaml/module.php/saml/sp/metadata.php/default-sp",
                      "level": "http://test.openconext.nl/assurance/loa2"
                    },
                    {
                      "name": "http://mock-sp",
                      "level": "http://test.openconext.nl/assurance/loa3"
                    }
                ],
                "name": "default-idp",
                "state": "prodaccepted",
                "type": "saml20-idp"
            },
            "2d96e27a-76cf-4ca2-ac70-ece5d4c49525": {
                "name": "empty-idp",
                "state": "prodaccepted",
                "type": "saml20-idp"
            }
	    }}';

        $client->request(
            'POST',
            'https://engine-api.dev.openconext.local/api/connections',
            [],
            [],
            [],
            $payload
        );
        $this->assertStatusCode(Response::HTTP_OK, $client);

        // check content type
        $isContentTypeJson = $client->getResponse()->headers->contains('Content-Type', 'application/json');
        $this->assertTrue($isContentTypeJson, 'Response should have Content-Type: application/json header');

        // check response status
        $body = $client->getResponse()->getContent();
        $result = json_decode($body, true);
        $this->assertTrue($result['success']);

        // validate data
        $metadata = $this->getStoredMetadata();

        $sp = $metadata['default-sp'];
        $this->assertSame(true, $sp->getCoins()->stepupAllowNoToken());
        $this->assertSame('http://test.openconext.nl/assurance/loa2', $sp->getCoins()->stepupRequireLoa());

        $idp = $metadata['default-idp'];
        $this->assertInstanceOf(StepupConnections::class, $idp->getCoins()->stepupConnections());
        $this->assertTrue($idp->getCoins()->stepupConnections()->hasConnections());
        $this->assertSame('http://test.openconext.nl/assurance/loa2', $idp->getCoins()->stepupConnections()->getLoa('https://serviceregistry.test2.openconext.nl/simplesaml/module.php/saml/sp/metadata.php/default-sp'));
        $this->assertSame('http://test.openconext.nl/assurance/loa3', $idp->getCoins()->stepupConnections()->getLoa('http://mock-sp'));

        $emptyIdp = $metadata['empty-idp'];
        $this->assertInstanceOf(StepupConnections::class, $emptyIdp->getCoins()->stepupConnections());
        $this->assertFalse($emptyIdp->getCoins()->stepupConnections()->hasConnections());
    }


    #[Group('Api')]
    #[Group('Connections')]
    #[Group('MetadataPush')]
    #[Test]
    public function pushing_data_to_engineblock_can_fail()
    {
        $client = $this->createAuthorizedClient();

        // The second 'step' will overwrite the entity id for the one entry. It only changes some case, resulting in
        // a sql error in Engine. That exception results in a 500 JSON response
        foreach ($this->failingConnectionsData() as $expectedHttpCode => $step) {
            $payload = $this->createJsonData($step);

            $client->request(
                'POST',
                'https://engine-api.dev.openconext.local/api/connections',
                [],
                [],
                [],
                $payload
            );
            $this->assertStatusCode($expectedHttpCode, $client);
            $this->assertJson($client->getResponse()->getContent());
        }
    }

    #[Group('Api')]
    #[Group('Connections')]
    #[Group('MetadataPush')]
    #[Test]
    public function pushing_entity_with_invalid_manipulation_code_returns_bad_request()
    {
        $client = $this->createAuthorizedClient();

        $payload = '{"connections":{"sp1":{
            "allow_all_entities":true,
            "allowed_connections":[],
            "metadata":{"name":{"en":"Test SP"}},
            "name":"https://sp.example.com",
            "state":"prodaccepted",
            "type":"saml20-sp",
            "manipulation_code":"$attributes[\"foo\"] = [\"bar\""
        }}}';

        $client->request('POST', 'https://engine-api.dev.openconext.local/api/connections', [], [], [], $payload);

        $this->assertStatusCode(Response::HTTP_BAD_REQUEST, $client);
        $this->assertJson($client->getResponse()->getContent());
        $message = json_decode($client->getResponse()->getContent());
        $this->assertStringContainsString('https://sp.example.com', $message);
    }

    #[Group('Api')]
    #[Group('Connections')]
    #[Group('MetadataPush')]
    #[Test]
    public function pushing_entity_with_valid_manipulation_code_succeeds()
    {
        $client = $this->createAuthorizedClient();

        $payload = '{"connections":{"sp1":{
            "allow_all_entities":true,
            "allowed_connections":[],
            "metadata":{"name":{"en":"Test SP"}},
            "name":"https://sp.example.com",
            "state":"prodaccepted",
            "type":"saml20-sp",
            "manipulation_code":"$attributes[\"foo\"] = [\"bar\"];"
        }}}';

        $client->request('POST', 'https://engine-api.dev.openconext.local/api/connections', [], [], [], $payload);

        $this->assertStatusCode(Response::HTTP_OK, $client);
    }

    #[Group('Api')]
    #[Group('Connections')]
    #[Group('MetadataPush')]
    #[Test]
    public function pushing_idp_with_discovery_missing_english_name_returns_bad_request(): void
    {
        $client = $this->createAuthorizedClient();

        $payload = '{"connections":{"idp1":{
            "allow_all_entities":true,
            "allowed_connections":[],
            "metadata":{
                "name":{"en":"Test IdP","nl":"Test IdP nl"},
                "discoveries":[{"name_nl":"Ontbrekend Engels"}],
                "SingleSignOnService":[{
                    "Binding":"urn:oasis:names:tc:SAML:2.0:bindings:HTTP-POST",
                    "Location":"https://idp.example.com/sso"
                }]
            },
            "name":"https://idp.example.com",
            "state":"prodaccepted",
            "type":"saml20-idp"
        }}}';

        $client->request('POST', 'https://engine-api.dev.openconext.local/api/connections', [], [], [], $payload);

        $this->assertStatusCode(Response::HTTP_BAD_REQUEST, $client);
        $this->assertJson($client->getResponse()->getContent());
        $isContentTypeJson = $client->getResponse()->headers->contains('Content-Type', 'application/json');
        $this->assertTrue($isContentTypeJson, 'Response should have Content-Type: application/json header');
        $this->assertStringContainsString('name_en', $client->getResponse()->getContent());
    }

    public static function invalidHttpMethodProvider()
    {
        return [
            'GET' => ['GET'],
            'DELETE' => ['DELETE'],
            'HEAD' => ['HEAD'],
            'PUT' => ['PUT'],
            'OPTIONS' => ['OPTIONS']
        ];
    }

    public static function invalidJsonPayloadProvider()
    {
        return [
            'string body' => ['"a-string"'],
            'integer body' => ['123'],
            'array body' => ['["an-array"]'],
            'empty object body' => ['{}'],
            'string connections' => ['{connections: "a-string"}'],
            'integer connections' => ['{connections: 1}'],
            'array connections' => ['{connections: ["a", "b", "c"]'],
        ];
    }

    private function assertStatusCode($expectedStatusCode, KernelBrowser $client)
    {
        $this->assertEquals($expectedStatusCode, $client->getResponse()->getStatusCode());
    }

    private function disableMetadataPushApiFeatureFor(KernelBrowser $client)
    {
        $mock = new FeatureConfiguration([
            'api.metadata_push' => false,
        ]);
        $client->getContainer()->set(FeatureConfiguration::class, $mock);
    }

    private function clearMetadataFixtures()
    {
        $queryBuilder = self::getContainer()->get('doctrine')->getConnection()->createQueryBuilder();
        assert($queryBuilder instanceof QueryBuilder);
        $queryBuilder
            ->delete(AbstractRole::TABLE_NAME)
            ->executeStatement();

        // TODO: Remove this code after sso_provider_roles_eb5 has been phased out
        $queryBuilder
            ->delete(AbstractRoleEb5::TABLE_NAME)
            ->executeStatement();
    }

    /**
     * @return ServiceProvider[]|IdentityProvider[]
     */
    private function getStoredMetadata()
    {
        $doctrine = self::getContainer()->get('doctrine');

        $doctrine->getManager()->clear();

        $results = [];

        $idp = $doctrine->getManager()->getRepository(ServiceProvider::class)->findAll();
        foreach ($idp as $role) {
            $results[$role->entityId] = $role;
        }

        $sp = $doctrine->getManager()->getRepository(IdentityProvider::class)->findAll();
        foreach ($sp as $role) {
            $results[$role->entityId] = $role;
        }

        return $results;
    }

    private function getStoredEb5EntityIds(): array
    {
        $entityIds = self::getContainer()->get('doctrine')->getConnection()->createQueryBuilder()
            ->select('entity_id')
            ->from(AbstractRoleEb5::TABLE_NAME)
            ->orderBy('entity_id')
            ->executeQuery()
            ->fetchFirstColumn();

        return $entityIds;
    }

    private function createJsonData($connections)
    {
        $connectionsJson = [];
        foreach ($connections as $data) {
            $connectionsJson[] = $this->createPayloadConnectionJson($data['uuid'], $data['entityId'], $data['name'], $data['type'], $data['coins'] ?? []);
        }
        $connectionsJson = implode(',', $connectionsJson);

        return sprintf('{"connections":{%s}}', $connectionsJson);
    }

    private function createPayloadConnectionJson($uuid, $entityId, $name, $type, $coins = [])
    {
        $coinsJson = '';
        if (!empty($coins)) {
            $coinsJson = '"coin": ' . json_encode($coins) . ',';
        }

        return sprintf(
            '"%1$s":{
            "allow_all_entities":true,
            "allowed_connections":[],
            "metadata":{
                %5$s
                "name":{
                    "en":"%3$s"
                    }
                },
            "name":"%2$s",
            "state":"prodaccepted",
            "type":"%4$s"
        }',
            $uuid,
            $entityId,
            $name,
            $type,
            $coinsJson
        );
    }

    private function validConnectionsData()
    {
        return [
            [
                [
                    'uuid' => '00000000-0000-0000-0000-000000000000',
                    'entityId' => 'https://my-idp.test/1',
                    'name' => 'SP0',
                    'type' => 'saml20-sp',
                ],
                [
                    'uuid' => '00000000-0000-0000-0000-000000000001',
                    'entityId' => 'https://my-sp.test/2',
                    'name' => 'SP1',
                    'type' => 'saml20-sp',
                ],[
                    'uuid' => '00000000-0000-0000-0000-000000000002',
                    'entityId' => 'https://my-idp.test/3',
                    'name' => 'IDP3',
                    'type' => 'saml20-idp',
                ],
            ],
            [
                [
                    'uuid' => '00000000-0000-0000-0000-000000000000',
                    'entityId' => 'https://my-idp.test/1',
                    'name' => 'SP0 updated',
                    'type' => 'saml20-sp',
                ],
                [
                    'uuid' => '00000000-0000-0000-0000-000000000001',
                    'entityId' => 'https://my-sp.test/2',
                    'name' => 'SP1 updated',
                    'type' => 'saml20-sp',
                ],[
                    'uuid' => '00000000-0000-0000-0000-000000000002',
                    'entityId' => 'https://my-idp.test/3',
                    'name' => 'IDP3 updated',
                    'type' => 'saml20-idp',
                ],
            ],
            [
                [
                    'uuid' => '00000000-0000-0000-0000-000000000001',
                    'entityId' => 'https://my-sp.test/2',
                    'name' => 'SP1',
                    'type' => 'saml20-sp',
                ],
            ],
        ];
    }


    private function validConnectionsWithCoinsData()
    {
        return [
            [
                'uuid' => '00000000-0000-0000-0000-000000000000',
                'entityId' => 'https://my-idp.test/1',
                'name' => 'SP0',
                'type' => 'saml20-sp',
                'coins' => [
                    'no_consent_required' => '0',
                    'transparant_issuer' => '1',
                    'trusted_proxy' => '1',
                    'display_unconnected_idps_wayf' => '0',
                    'eula' => 'eula',
                    'do_not_add_attribute_aliases' => '1',
                    'policy_enforcement_decision_required' => '0',
                    'requesterid_required' => '1',
                    'sign_response' => '0',
                    // abstract
                    'disable_scoping' => '0',
                    'additional_logging' => '1',
                    'signature_method' => 'signature-method',
                ],
                'expected-coins' => [
                    'isConsentRequired' => true,
                    'isTransparentIssuer' => true,
                    'isTrustedProxy' => true,
                    'displayUnconnectedIdpsWayf' => false,
                    'termsOfServiceUrl' => 'eula',
                    'skipDenormalization' => true,
                    'policyEnforcementDecisionRequired' => false,
                    'requesteridRequired' => true,
                    'signResponse' => false,
                    // abstract
                    'disableScoping' => false,
                    'additionalLogging' => true,
                    'signatureMethod' => 'signature-method',
                ]
            ],
            [
                'uuid' => '00000000-0000-0000-0000-000000000001',
                'entityId' => 'https://my-idp.test/2',
                'name' => 'IDP1',
                'type' => 'saml20-idp',
                'coins' => [
                    'schachomeorganization' => 'schac-home-organization',
                    'hidden' => '0',
                    // abstract
                    'disable_scoping' => '0',
                    'additional_logging' => '1',
                    'signature_method' => 'signature-method',
                ],
                'expected-coins' => [
                    'schacHomeOrganization' => 'schac-home-organization',
                    'hidden' => false,
                    // abstract
                    'disableScoping' => false,
                    'additionalLogging' => true,
                    'signatureMethod' => 'signature-method',
                ]
            ],
            [
                'uuid' => '00000000-0000-0000-0000-000000000002',
                'entityId' => 'https://my-idp.test/1',
                'name' => 'SP0',
                'type' => 'saml20-sp',
                'coins' => [
                    'transparant_issuer' => true,
                    'trusted_proxy' => false,
                    'display_unconnected_idps_wayf' => '1',
                    'requesterid_required' => '0',
                    'policy_enforcement_decision_required' => '-1',
                ],
                'expected-coins' => [
                    'isTransparentIssuer' => true,
                    'isTrustedProxy' => false,
                    'displayUnconnectedIdpsWayf' => true,
                    'requesteridRequired' => false,
                    'policyEnforcementDecisionRequired' => true,
                ]
            ],
        ];
    }

    private function failingConnectionsData()
    {
        return
            [
                200 => [
                    [
                        'uuid' => '00000000-0000-0000-0000-000000000000',
                        'entityId' => 'https://my-idp.test/1',
                        'name' => 'SP0',
                        'type' => 'saml20-sp',
                    ],
                ],
                500 => [
                    [
                        'uuid' => '00000000-0000-0000-0000-000000000000',
                        'entityId' => 'https://mY-iDp.test/1',
                        'name' => 'SP0',
                        'type' => 'saml20-sp',
                    ],
                ]
            ];
    }

    /**
     * @return KernelBrowser
     */
    private function createAuthorizedClient(): KernelBrowser
    {
        $client = static::createClient();
        $client->setServerParameters([
            'PHP_AUTH_USER' => self::getContainer()->getParameter('api.users.metadataPush.username'),
            'PHP_AUTH_PW' => self::getContainer()->getParameter('api.users.metadataPush.password'),
        ]);
        return $client;
    }
}
