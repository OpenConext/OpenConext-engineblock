Feature:
  In order to enforce all authentication processing stages (input filters, Stepup, SRAM, consent)
  As an EngineBlock
  I must reject external HTTP requests to /authentication/proxy/processed-assertion

  Background:
    Given an EngineBlock instance on "dev.openconext.local"
      And no registered SPs
      And no registered Idps
      And an Identity Provider named "Allowed-IdP"
      And an Identity Provider named "Other-IdP"
      And a Service Provider named "Target-SP"

  Scenario: Replaying an IdP SAMLResponse to processed-assertion cannot bypass consent, ARP, or reserved isMemberOf filtering
    Given SP "Target-SP" is not connected to IdP "Other-IdP"
      And SP "Target-SP" allows an attribute named "urn:mace:dir:attribute-def:uid"
      And the IdP "Allowed-IdP" sends attribute "urn:mace:dir:attribute-def:mail" with value "secret@example.org"
      And the IdP "Allowed-IdP" sends attribute "urn:mace:dir:attribute-def:isMemberOf" with value "urn:collab:org:surf.nl"
     When I log in at "Target-SP"
      And I pass through EngineBlock
      And I capture the IdP SAMLResponse
      And I pass through the IdP
     Then the response should contain "Target-SP will receive"
     When I post the captured SAMLResponse to "/authentication/proxy/processed-assertion"
     Then the response status code should be 404
      And the response should not contain "/functional-testing/Target-SP/acs"

  Scenario: Replaying an IdP SAMLResponse to processed-assertion cannot bypass Stepup MFA
    Given SP "Target-SP" is not connected to IdP "Other-IdP"
      And the SP "Target-SP" requires Stepup LoA "http://dev.openconext.local/assurance/loa3"
     When I log in at "Target-SP"
      And I pass through EngineBlock
      And I capture the IdP SAMLResponse
      And I pass through the IdP
     Then the response should contain "/authentication/stepup/consume-assertion"
     When I post the captured SAMLResponse to "/authentication/proxy/processed-assertion"
     Then the response status code should be 404
      And the response should not contain "/functional-testing/Target-SP/acs"

  Scenario: Reusing a same-SP AuthnRequest ID with a second IdP cannot bypass PDP via processed-assertion
    Given SP "Target-SP" requires a policy enforcement decision
      And SP "Target-SP" uses AuthnRequest ID "_processedassertionbypass000000000000001"
      And pdp gives a permit response
     When I log in at "Target-SP"
      And I select "Allowed-IdP" on the WAYF
      And I pass through EngineBlock
      And I pass through the IdP
     Then the response should contain "Target-SP will receive"
     When pdp gives a deny response
      And SP "Target-SP" scopes its request to IDP "Other-IdP"
      And I log in at "Target-SP"
      And I pass through EngineBlock
      And I capture the IdP SAMLResponse
      And I post the captured SAMLResponse to "/authentication/proxy/processed-assertion"
     Then the response status code should be 404
      And the response should not contain "/functional-testing/Target-SP/acs"

  Scenario: Posting an IdP SAMLResponse directly to processed-assertion without a prior paused login is rejected
    Given SP "Target-SP" is not connected to IdP "Other-IdP"
     When I log in at "Target-SP"
      And I pass through EngineBlock
      And I capture the IdP SAMLResponse
      And I post the captured SAMLResponse to "/authentication/proxy/processed-assertion"
     Then the response status code should be 404
      And the response should not contain "/functional-testing/Target-SP/acs"
