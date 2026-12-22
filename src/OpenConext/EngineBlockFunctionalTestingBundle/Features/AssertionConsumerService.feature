Feature:
  In order to deliver the SAML response to the right place
  As EngineBlock
  I need to select the Assertion Consumer Service of the SP according to the AuthnRequest and the SP metadata,
  and to build a response that is valid for that SP

  Background:
    Given an EngineBlock instance on "dev.openconext.local"
      And no registered SPs
      And no registered Idps
      And an Identity Provider named "ACS-IdP"
      And a Service Provider named "ACS-SP"
      And SP "ACS-SP" does not require consent

  Scenario: Without a preference the first ACS with a supported binding is used
    Given SP "ACS-SP" has the following ACS endpoints:
      | index | binding       | endpoint  |
      | 0     | HTTP-Artifact | artifact  |
      | 1     | HTTP-POST     | first     |
      | 2     | HTTP-POST     | second    |
     When I log in at "ACS-SP"
      And I pass through EngineBlock
      And I pass through the IdP
      And I pass through EngineBlock
     Then the SAML response for SP "ACS-SP" should be delivered to ACS endpoint "first"

  Scenario: The ACS that is requested by index is used
    Given SP "ACS-SP" has the following ACS endpoints:
      | index | binding   | endpoint |
      | 1     | HTTP-POST | first    |
      | 2     | HTTP-POST | second   |
      And SP "ACS-SP" requests ACS index 2
     When I log in at "ACS-SP"
      And I pass through EngineBlock
      And I pass through the IdP
      And I pass through EngineBlock
     Then the SAML response for SP "ACS-SP" should be delivered to ACS endpoint "second"

  Scenario: An ACS index that is not in the metadata falls back to the default ACS
    Given SP "ACS-SP" has the following ACS endpoints:
      | index | binding   | endpoint |
      | 1     | HTTP-POST | first    |
      | 2     | HTTP-POST | second   |
      And SP "ACS-SP" requests ACS index 99
     When I log in at "ACS-SP"
      And I pass through EngineBlock
      And I pass through the IdP
      And I pass through EngineBlock
     Then the SAML response for SP "ACS-SP" should be delivered to ACS endpoint "first"

  Scenario: ACS index 0 is not honoured as an explicit choice
    Given SP "ACS-SP" has the following ACS endpoints:
      | index | binding   | endpoint |
      | 1     | HTTP-POST | first    |
      | 0     | HTTP-POST | zero     |
      And SP "ACS-SP" requests ACS index 0
     When I log in at "ACS-SP"
      And I pass through EngineBlock
      And I pass through the IdP
      And I pass through EngineBlock
     Then the SAML response for SP "ACS-SP" should be delivered to ACS endpoint "first"

  Scenario: An ACS index that points to a binding EngineBlock cannot respond to ends in an unknown error
    Given SP "ACS-SP" has the following ACS endpoints:
      | index | binding       | endpoint |
      | 1     | HTTP-POST     | first    |
      | 2     | HTTP-Artifact | artifact |
      And SP "ACS-SP" requests ACS index 2
     When I log in at "ACS-SP"
      And I pass through EngineBlock
      And I pass through the IdP
     Then the url should match "/feedback/unknown-error"
      And I should see "Error - An error occurred"
      And I should see ART code "40157"

  Scenario: An SP without any ACS that has a supported binding gets an error instead of a response
    Given SP "ACS-SP" has the following ACS endpoints:
      | index | binding       | endpoint |
      | 1     | HTTP-Artifact | artifact |
     When I log in at "ACS-SP"
      And I pass through EngineBlock
      And I pass through the IdP
     Then the url should match "/feedback/unknown-error"
      And I should see "Error - An error occurred"
      And I should see ART code "36282"

  Scenario: A requested ProtocolBinding other than HTTP-POST falls back to the default ACS
    Given SP "ACS-SP" has the following ACS endpoints:
      | index | binding   | endpoint |
      | 1     | HTTP-POST | first    |
      | 2     | HTTP-POST | second   |
      And SP "ACS-SP" requests the ACS URL of endpoint "second"
      And the SP requests ProtocolBinding "urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect"
     When I log in at "ACS-SP"
      And I pass through EngineBlock
      And I pass through the IdP
      And I pass through EngineBlock
     Then the SAML response for SP "ACS-SP" should be delivered to ACS endpoint "first"

  Scenario: An ACS URL that is in the metadata is used
    Given SP "ACS-SP" has the following ACS endpoints:
      | index | binding   | endpoint |
      | 1     | HTTP-POST | first    |
      | 2     | HTTP-POST | second   |
      And SP "ACS-SP" requests the ACS URL of endpoint "second"
     When I log in at "ACS-SP"
      And I pass through EngineBlock
      And I pass through the IdP
      And I pass through EngineBlock
     Then the SAML response for SP "ACS-SP" should be delivered to ACS endpoint "second"

  Scenario: An unsigned request with an ACS URL that is not in the metadata falls back to the default ACS
    Given SP "ACS-SP" has the following ACS endpoints:
      | index | binding   | endpoint |
      | 1     | HTTP-POST | first    |
      And SP "ACS-SP" requests the ACS URL of endpoint "unregistered"
     When I log in at "ACS-SP"
      And I pass through EngineBlock
      And I pass through the IdP
      And I pass through EngineBlock
     Then the SAML response for SP "ACS-SP" should be delivered to ACS endpoint "first"

  Scenario: A signed request with an ACS URL that is not in the metadata is accepted as is
    Given SP "ACS-SP" has the following ACS endpoints:
      | index | binding   | endpoint |
      | 1     | HTTP-POST | first    |
      And SP "ACS-SP" signs its requests
      And SP "ACS-SP" requests the ACS URL of endpoint "unregistered"
     When I log in at "ACS-SP"
      And I pass through EngineBlock
      And I pass through the IdP
      And I pass through EngineBlock
     Then the SAML response for SP "ACS-SP" should be delivered to ACS endpoint "unregistered"

  Scenario: The response is a valid response to the AuthnRequest of the SP
     When I log in at "ACS-SP"
      And I pass through EngineBlock
      And I pass through the IdP
      And I pass through EngineBlock
     Then the SAML response should be a regular response to the AuthnRequest of SP "ACS-SP"
      And the assertion should be valid from now for at most five minutes

  Scenario: An IdP initiated response does not refer to any AuthnRequest
     When An IdP initiated Single Sign on for SP "ACS-SP" is triggered by IdP "ACS-IdP"
      And I pass through EngineBlock
      And I pass through the IdP
      And I pass through EngineBlock
     Then the SAML response should not refer to any AuthnRequest

  Scenario: Without transparency EngineBlock is the issuer of the response
     When I log in at "ACS-SP"
      And I pass through EngineBlock
      And I pass through the IdP
      And I pass through EngineBlock
     Then the SAML response should not be issued by IdP "ACS-IdP"

  Scenario: A transparent AuthnRequest makes the IdP the issuer of the response
    Given SP "ACS-SP" sends its AuthnRequest transparently via IdP "ACS-IdP"
     When I log in at "ACS-SP"
      And I pass through EngineBlock
      And I pass through the IdP
      And I pass through EngineBlock
     Then the SAML response should be issued by IdP "ACS-IdP"
      And the assertion should list IdP "ACS-IdP" as its only authenticating authority

  Scenario: An SP that is a transparent issuer receives the IdP as the issuer of the response
    Given SP "ACS-SP" is a transparent issuer
     When I log in at "ACS-SP"
      And I pass through EngineBlock
      And I pass through the IdP
      And I pass through EngineBlock
     Then the SAML response should be issued by IdP "ACS-IdP"
      And the assertion should list IdP "ACS-IdP" as its only authenticating authority
