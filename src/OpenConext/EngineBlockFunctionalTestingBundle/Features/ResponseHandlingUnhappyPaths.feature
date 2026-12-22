Feature:
  In order to know how EngineBlock treats responses that arrive in unexpected circumstances
  As a maintainer
  I want the current behaviour to be pinned, so a change in it shows up as a failing test

  Background:
    Given an EngineBlock instance on "dev.openconext.local"
      And no registered SPs
      And no registered Idps
      And an Identity Provider named "IdP"
      And a Service Provider named "SP"

  Scenario: The same SAML response is accepted again when it is posted a second time
    When I log in at "SP"
      And I pass through EngineBlock
      And I remember the SAML response that the IdP is about to send
      And I pass through the IdP
      And I give my consent
      And I pass through EngineBlock
     Then there should be 1 login granted log records
    When I post the remembered SAML response to EngineBlock again
     Then the url should match "/authentication/sp/consume-assertion"
      And the response should contain "functional-testing/SP/acs"
      And there should be 2 login granted log records

  Scenario: The response is refused when the SP loses its connection to the IdP while the user is logging in
    When I log in at "SP"
      And I pass through EngineBlock
      And SP "SP" is not connected to IdP "IdP"
      And I pass through the IdP
     Then the url should match "/feedback/unknown-error"
      And there should be 0 login granted log records
