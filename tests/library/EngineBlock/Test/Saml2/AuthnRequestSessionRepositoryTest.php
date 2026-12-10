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

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Exception\SessionNotFoundException;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

class EngineBlock_Test_Saml2_AuthnRequestSessionRepositoryTest extends TestCase
{
    private Session $session;
    private RequestStack $requestStack;
    private EngineBlock_Saml2_AuthnRequestSessionRepository $repo;

    protected function setUp(): void
    {
        $this->session = new Session(new MockArraySessionStorage());
        $this->requestStack = $this->createStub(RequestStack::class);
        $this->requestStack->method('getSession')->willReturn($this->session);
        $this->repo = new EngineBlock_Saml2_AuthnRequestSessionRepository($this->requestStack);
    }

    private function makeRequest(
        string $id,
        ?string $issuer = null,
        array $requesterIds = []
    ): EngineBlock_Saml2_AuthnRequestAnnotationDecorator {
        $request = EngineBlock_Test_Saml2_MessageFixtures::annotatedAuthnRequest(['id' => $id, 'issuer' => $issuer]);
        if ($requesterIds !== []) {
            $request->setRequesterID($requesterIds);
        }

        return $request;
    }

    public function test_consuming_without_a_session_reports_notice_severity(): void
    {
        $repo = new EngineBlock_Saml2_AuthnRequestSessionRepository(new RequestStack());

        try {
            $repo->consumePendingRequest('_idp', 'https://idp', 'https://engine/acs', 1001);
            self::fail('Expected session-lost feedback');
        } catch (EngineBlock_Corto_Module_Services_SessionLostException $exception) {
            self::assertSame(EngineBlock_Exception::CODE_NOTICE, $exception->getSeverity());
            self::assertInstanceOf(SessionNotFoundException::class, $exception->getPrevious());
        }
    }

    public function test_store_rejects_an_existing_request_from_a_removed_class(): void
    {
        $legacy = unserialize('O:21:"SAML2_Removed_Message":0:{}');
        $this->session->set('SAMLRequest', ['_old' => $legacy]);

        $this->expectException(EngineBlock_Corto_Module_Services_SessionLostException::class);
        try {
            $this->repo->store($this->makeRequest('_old'));
        } finally {
            self::assertSame($legacy, $this->session->get('SAMLRequest')['_old']);
        }
    }

    public function test_store_saves_request(): void
    {
        $request = $this->makeRequest('_sp-request-A');

        $this->repo->store($request);

        $this->assertSame($request, $this->repo->findRequestById('_sp-request-A'));
    }

    public function test_request_id_reused_by_other_issuer_is_rejected(): void
    {
        $first = $this->makeRequest('_r', 'https://sp-a');
        $second = $this->makeRequest('_r', 'https://sp-b');
        $this->repo->store($first);

        try {
            $this->repo->assertRequestIdNotUsedByOtherIssuer($second);
            $this->fail('Expected reuse of the request ID by another issuer to be rejected');
        } catch (EngineBlock_Corto_Module_Bindings_Exception $e) {
        }

        $this->expectException(EngineBlock_Corto_Module_Bindings_Exception::class);
        try {
            $this->repo->store($second);
        } finally {
            $this->assertSame($first, $this->repo->findRequestById('_r'));
        }
    }

    public function test_request_id_reused_by_same_issuer_is_accepted(): void
    {
        $first = $this->makeRequest('_r', 'https://sp-a');
        $resubmit = $this->makeRequest('_r', 'https://sp-a');

        $this->repo->store($first);
        $this->repo->assertRequestIdNotUsedByOtherIssuer($resubmit);
        $this->repo->store($resubmit);

        $this->assertSame($resubmit, $this->repo->findRequestById('_r'));
    }

    public function test_request_id_reused_for_other_sp_behind_same_proxy_is_rejected(): void
    {
        $first = $this->makeRequest('_r', 'https://proxy', ['https://sp-a']);
        $this->repo->store($first);

        $this->expectException(EngineBlock_Corto_Module_Bindings_Exception::class);
        try {
            $this->repo->assertRequestIdNotUsedByOtherIssuer(
                $this->makeRequest('_r', 'https://proxy', ['https://sp-a', 'https://sp-b'])
            );
        } finally {
            $this->assertSame($first, $this->repo->findRequestById('_r'));
        }
    }

    public function test_request_id_reused_by_proxy_without_requester_id_is_rejected(): void
    {
        $this->repo->store($this->makeRequest('_r', 'https://proxy', ['https://sp-a']));

        $this->expectException(EngineBlock_Corto_Module_Bindings_Exception::class);
        $this->repo->assertRequestIdNotUsedByOtherIssuer($this->makeRequest('_r', 'https://proxy'));
    }

    public function test_request_id_reused_for_same_sp_behind_same_proxy_is_accepted(): void
    {
        $this->repo->store($this->makeRequest('_r', 'https://proxy', ['https://sp-x', 'https://sp-a']));
        $resubmit = $this->makeRequest('_r', 'https://proxy', ['https://sp-a']);

        $this->repo->assertRequestIdNotUsedByOtherIssuer($resubmit);
        $this->repo->store($resubmit);

        $this->assertSame($resubmit, $this->repo->findRequestById('_r'));
    }

    public function test_link_stores_the_linked_request(): void
    {
        $spRequest = $this->makeRequest('_r', 'https://sp-a');
        $this->repo->store($spRequest);
        $this->repo->link($this->makeRequest('_eb1'), $spRequest);

        $this->assertSame($spRequest, $this->repo->findLinkedRequest('_eb1'));
    }

    public function test_linked_request_is_not_affected_by_overwriting_the_stored_request(): void
    {
        $spRequest = $this->makeRequest('_r', 'https://sp-a');
        $this->repo->store($spRequest);
        $this->repo->link($this->makeRequest('_eb1'), $spRequest);

        $this->session->set('SAMLRequest', ['_r' => $this->makeRequest('_r', 'https://sp-b')]);

        $this->assertSame($spRequest, $this->repo->findLinkedRequest('_eb1'));
    }

    public function test_find_linked_request_returns_null_for_legacy_link_without_request(): void
    {
        $this->session->set('SAMLRequest', ['_r' => $this->makeRequest('_r', 'https://sp-a')]);
        $this->session->set('SAMLRequestLinks', ['_eb1' => '_r']);

        $this->assertNull($this->repo->findLinkedRequest('_eb1'));
        $this->assertNull($this->repo->findLinkedRequest(null));
    }

    public function test_find_request_by_id_returns_null_for_unknown_id(): void
    {
        $this->assertNull($this->repo->findRequestById('_unknown'));
    }

    public function test_link_stores_request_mapping(): void
    {
        $spRequest  = $this->makeRequest('_sp-request-A');
        $idpRequest = $this->makeRequest('_idp-request-B');

        $this->repo->store($spRequest);
        $this->repo->link($idpRequest, $spRequest);

        $this->assertSame('_sp-request-A', $this->repo->findLinkedRequestId('_idp-request-B'));
    }

    public function test_find_linked_request_id_returns_null_for_unknown_id(): void
    {
        $this->assertNull($this->repo->findLinkedRequestId('_unknown'));
    }

    public function test_find_linked_request_id_returns_null_for_null_input(): void
    {
        $this->assertNull($this->repo->findLinkedRequestId(null));
    }

    public function test_store_and_find_multiple_requests(): void
    {
        $req1 = $this->makeRequest('_req-1');
        $req2 = $this->makeRequest('_req-2');

        $this->repo->store($req1);
        $this->repo->store($req2);

        $this->assertSame($req1, $this->repo->findRequestById('_req-1'));
        $this->assertSame($req2, $this->repo->findRequestById('_req-2'));
    }

    public function test_store_is_noop_when_no_session_available(): void
    {
        $requestStack = $this->createMock(RequestStack::class);
        $requestStack->method('getSession')
            ->willThrowException(new SessionNotFoundException());

        $repo = new EngineBlock_Saml2_AuthnRequestSessionRepository($requestStack);
        $request = $this->makeRequest('_req-A');

        $repo->store($request); // must not throw

        $this->assertNull($this->repo->findRequestById('_req-A'));
    }

    public function test_link_is_noop_when_no_session_available(): void
    {
        $requestStack = $this->createMock(RequestStack::class);
        $requestStack->method('getSession')
            ->willThrowException(new SessionNotFoundException());

        $repo = new EngineBlock_Saml2_AuthnRequestSessionRepository($requestStack);
        $spRequest  = $this->makeRequest('_sp-A');
        $idpRequest = $this->makeRequest('_idp-B');

        $repo->link($idpRequest, $spRequest); // must not throw

        $this->assertNull($this->repo->findLinkedRequestId('_idp-B'));
    }

    public function test_find_request_is_noop_when_no_session_available(): void
    {
        $requestStack = $this->createMock(RequestStack::class);
        $requestStack->method('getSession')
            ->willThrowException(new SessionNotFoundException());

        $repo = new EngineBlock_Saml2_AuthnRequestSessionRepository($requestStack);

        $this->assertNull($repo->findRequestById('_req-A'));
    }

    public function test_find_linked_is_noop_when_no_session_available(): void
    {
        $requestStack = $this->createMock(RequestStack::class);
        $requestStack->method('getSession')
            ->willThrowException(new SessionNotFoundException());

        $repo = new EngineBlock_Saml2_AuthnRequestSessionRepository($requestStack);

        $this->assertNull($repo->findLinkedRequestId('_req-A'));
    }

    public function test_stored_requests_and_links_survive_session_serialization(): void
    {
        $spRequest = $this->makeRequest('_sp-request-A');
        $spRequest->setKeyId('20260101');
        $this->repo->store($spRequest);
        $this->repo->link($this->makeRequest('_idp-request-B'), $spRequest);

        $this->session->replace(unserialize(serialize($this->session->all())));

        $restored = $this->repo->findRequestById('_sp-request-A');
        $this->assertNotSame($spRequest, $restored);
        $this->assertSame('_sp-request-A', $restored->getId());
        $this->assertSame('20260101', $restored->getKeyId());
        $this->assertSame('_sp-request-A', $this->repo->findLinkedRequestId('_idp-request-B'));
    }

    public function test_request_stored_by_another_release_restarts_the_flow(): void
    {
        $class = EngineBlock_Saml2_AuthnRequestAnnotationDecorator::class;
        $legacy = unserialize(sprintf('O:%d:"%s"%s', strlen($class), $class, substr(serialize(['keyId' => null]), 1)));
        $this->session->set('SAMLRequest', ['_old' => $legacy]);

        $this->expectException(EngineBlock_Corto_Module_Services_SessionLostException::class);
        $this->repo->findRequestById('_old');
    }

    public function test_request_of_an_unknown_class_restarts_the_flow(): void
    {
        $this->session->set('SAMLRequest', ['_old' => unserialize('O:21:"SAML2_Removed_Message":0:{}')]);

        $this->expectException(EngineBlock_Corto_Module_Services_SessionLostException::class);
        $this->repo->findRequestById('_old');
    }

    public function test_linked_request_survives_session_serialization(): void
    {
        $spRequest = $this->makeRequest('_sp-request-A', 'https://sp-a');
        $this->repo->link($this->makeRequest('_idp-request-B'), $spRequest);

        $this->session->replace(unserialize(serialize($this->session->all())));

        $restored = $this->repo->findLinkedRequest('_idp-request-B');
        $this->assertNotSame($spRequest, $restored);
        $this->assertSame('_sp-request-A', $restored->getId());
        $this->assertSame('https://sp-a', $restored->getIssuerValue());
    }

    public function test_linked_request_stored_by_another_release_restarts_the_flow(): void
    {
        $class = EngineBlock_Saml2_AuthnRequestAnnotationDecorator::class;
        $legacy = unserialize(sprintf('O:%d:"%s"%s', strlen($class), $class, substr(serialize(['keyId' => null]), 1)));
        $this->session->set('SAMLRequestLinkedRequests', ['_old' => $legacy]);

        $this->expectException(EngineBlock_Corto_Module_Services_SessionLostException::class);
        $this->repo->findLinkedRequest('_old');
    }

    public function test_linked_request_of_an_unknown_class_restarts_the_flow(): void
    {
        $this->session->set('SAMLRequestLinkedRequests', ['_old' => unserialize('O:21:"SAML2_Removed_Message":0:{}')]);

        $this->expectException(EngineBlock_Corto_Module_Services_SessionLostException::class);
        $this->repo->findLinkedRequest('_old');
    }

    public function test_pending_request_is_consumed_once_and_its_sp_link_remains(): void
    {
        $this->linkPendingRequest();
        $this->session->replace(unserialize(serialize($this->session->all())));
        $this->repo->consumePendingRequest('_idp', 'https://idp', 'https://engine/acs', 1001);
        $this->assertSame('_sp', $this->repo->findLinkedRequestId('_idp'));

        $this->expectException(EngineBlock_Corto_Module_Services_SessionLostException::class);
        $this->repo->consumePendingRequest('_idp', 'https://idp', 'https://engine/acs', 1002);
    }

    #[DataProvider('invalidPendingRequestProvider')]
    public function test_pending_request_rejects_expiry_and_wrong_target(
        string $issuer,
        string $destination,
        int $now,
        string $exception
    ): void {
        $this->linkPendingRequest();
        $this->expectException($exception);
        $this->repo->consumePendingRequest('_idp', $issuer, $destination, $now);
    }

    public static function invalidPendingRequestProvider(): array
    {
        return [
            'expired at boundary' => ['https://idp', 'https://engine/acs', 2800, EngineBlock_Corto_Module_Services_SessionLostException::class],
            'future request' => ['https://idp', 'https://engine/acs', 939, EngineBlock_Corto_Module_Services_SessionLostException::class],
            'another IdP' => ['https://other-idp', 'https://engine/acs', 1001, EngineBlock_Corto_Module_Bindings_VerificationException::class],
            'another ACS' => ['https://idp', 'https://engine/stepup', 1001, EngineBlock_Corto_Module_Bindings_VerificationException::class],
        ];
    }

    public function test_wrong_target_does_not_consume_the_legitimate_pending_request(): void
    {
        $this->linkPendingRequest();
        try {
            $this->repo->consumePendingRequest('_idp', 'https://other-idp', 'https://engine/acs', 1001);
            $this->fail('A response from a different IdP must be rejected');
        } catch (EngineBlock_Corto_Module_Bindings_VerificationException) {
            $this->repo->consumePendingRequest('_idp', 'https://idp', 'https://engine/acs', 2799);
            $this->assertSame('_sp', $this->repo->findLinkedRequestId('_idp'));
        }
    }

    public function test_configured_lifetime_applies_at_the_expiry_boundary(): void
    {
        $this->repo = new EngineBlock_Saml2_AuthnRequestSessionRepository($this->requestStack, 600);
        $this->linkPendingRequest();
        $this->linkPendingRequest('_second-idp-request');

        $this->repo->consumePendingRequest('_idp', 'https://idp', 'https://engine/acs', 1599);
        $this->assertSame('_sp', $this->repo->findLinkedRequestId('_idp'));

        $this->expectException(EngineBlock_Corto_Module_Services_SessionLostException::class);
        $this->repo->consumePendingRequest('_second-idp-request', 'https://idp', 'https://engine/acs', 1600);
    }

    public function test_linking_prunes_expired_pending_requests_and_keeps_their_sp_links(): void
    {
        $this->linkPendingRequest('_expired');
        $this->linkPendingRequest('_recent', 2799);
        $this->linkPendingRequest('_new', 2800);

        $this->assertSame(['_recent', '_new'], array_keys($this->session->get('SAMLRequestPending')));
        $this->assertSame('_sp', $this->repo->findLinkedRequestId('_expired'));
    }

    public function test_expired_pending_request_is_logged_separately(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('notice')
            ->with(
                'Pending authentication request expired before IdP response arrived',
                [
                    'request_id' => '_idp',
                    'identity_provider' => 'https://idp',
                    'elapsed_seconds' => 1805,
                    'lifetime_seconds' => 1800,
                ]
            );

        $this->repo = new EngineBlock_Saml2_AuthnRequestSessionRepository(
            $this->requestStack,
            EngineBlock_Saml2_AuthnRequestSessionRepository::REQUEST_LIFETIME_SECONDS,
            $logger
        );
        $this->linkPendingRequest();

        $this->expectException(EngineBlock_Corto_Module_Services_SessionLostException::class);
        $this->expectExceptionMessage('The authentication request has expired');
        $this->repo->consumePendingRequest('_idp', 'https://idp', 'https://engine/acs', 2805);
    }

    public function test_missing_pending_request_does_not_log_expiry(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('notice');

        $this->repo = new EngineBlock_Saml2_AuthnRequestSessionRepository(
            $this->requestStack,
            EngineBlock_Saml2_AuthnRequestSessionRepository::REQUEST_LIFETIME_SECONDS,
            $logger
        );

        $this->expectException(EngineBlock_Corto_Module_Services_SessionLostException::class);
        $this->expectExceptionMessage('The authentication request is no longer pending');
        $this->repo->consumePendingRequest('_missing', 'https://idp', 'https://engine/acs', 1001);
    }

    private function linkPendingRequest(string $id = '_idp', int $issueInstant = 1000): void
    {
        $spRequest = $this->makeRequest('_sp');
        $idpRequest = EngineBlock_Test_Saml2_MessageFixtures::annotatedAuthnRequest([
            'id' => $id, 'issueInstant' => $issueInstant, 'acsUrl' => 'https://engine/acs',
        ]);
        $this->repo->store($spRequest);
        $this->repo->link($idpRequest, $spRequest, 'https://idp');
    }
}
