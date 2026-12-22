Feature:
  In order to give a user the same persistent NameID at an SP on every login
  As EngineBlock
  I need to store the persistent NameID I generated and keep handing out the stored one

  Background:
    Given an EngineBlock instance on "dev.openconext.local"
    And no registered SPs
    And no registered Idps
    And no persistent NameIDs have been stored yet
    And an Identity Provider named "SSO-IdP"
    And the IdP "SSO-IdP" sends attribute "urn:mace:dir:attribute-def:uid" with value "persistent-user"
    And the IdP "SSO-IdP" sends attribute "urn:mace:terena.org:attribute-def:schacHomeOrganization" with value "example.org"
    And a Service Provider named "SSO-SP"
    And SP "SSO-SP" uses the Persistent NameID format
    And SP "SSO-SP" does not require consent

  Scenario: The persistent NameID that was generated for the first login is stored
    When I log in at "SSO-SP"
    And I pass through EngineBlock
    And I pass through the IdP
    And I pass through EngineBlock
    Then the response should match xpath '/samlp:Response/saml:Assertion/saml:Subject/saml:NameID[@Format="urn:oasis:names:tc:SAML:2.0:nameid-format:persistent"]'
    And there should be 1 stored persistent NameID
    And the stored persistent NameID should be the NameID of the SAML response

  Scenario: The stored persistent NameID is handed out again instead of a newly generated one
    When I log in at "SSO-SP"
    And I pass through EngineBlock
    And I pass through the IdP
    And I pass through EngineBlock
    And the stored persistent NameID is replaced by "0123456789012345678901234567890123456789"
    And I log in at "SSO-SP"
    And I pass through EngineBlock
    And I pass through the IdP
    And I pass through EngineBlock
    Then the NameID of the SAML response should be "0123456789012345678901234567890123456789"
    And there should be 1 stored persistent NameID

  Scenario: The same user gets a different persistent NameID at each SP
    Given a Service Provider named "Other-SP"
    And SP "Other-SP" uses the Persistent NameID format
    And SP "Other-SP" does not require consent
    When I log in at "SSO-SP"
    And I pass through EngineBlock
    And I pass through the IdP
    And I pass through EngineBlock
    And I remember the NameID of the SAML response as "first"
    And I log in at "Other-SP"
    And I pass through EngineBlock
    And I pass through the IdP
    And I pass through EngineBlock
    And I remember the NameID of the SAML response as "second"
    Then the remembered NameIDs "first" and "second" should be different
    And there should be 2 stored persistent NameIDs
    And the stored persistent NameIDs should be exactly the remembered NameIDs "first" and "second"

  Scenario: A transient NameID is not stored as a persistent NameID
    Given SP "SSO-SP" uses the Transient NameID format
    When I log in at "SSO-SP"
    And I pass through EngineBlock
    And I pass through the IdP
    And I pass through EngineBlock
    Then the response should match xpath '/samlp:Response/saml:Assertion/saml:Subject/saml:NameID[@Format="urn:oasis:names:tc:SAML:2.0:nameid-format:transient"]'
    And there should be 0 stored persistent NameIDs
