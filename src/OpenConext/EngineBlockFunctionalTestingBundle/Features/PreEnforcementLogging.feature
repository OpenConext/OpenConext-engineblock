Feature:
  In order to prepare Service Providers and Identity Providers for stricter checks in a future release
  As an EngineBlock operator
  I need EngineBlock to log what those checks would reject, without rejecting it yet

  Background:
    Given an EngineBlock instance on "dev.openconext.local"
    And no registered SPs
    And no registered Idps
    And an Identity Provider named "Logging-IdP"
    And a Service Provider named "Logging-SP"
    # Like real SPs, send an absolute Destination; the mock SP sends the path by default.
    And SP "Logging-SP" sends its AuthnRequest with Destination "https://engine.dev.openconext.local/authentication/idp/single-sign-on"

  Scenario: An unsigned request with the expected Destination is not reported
    When I log in at "Logging-SP"
    And I pass through EngineBlock
    And I pass through the IdP
    And I give my consent
    And I pass through EngineBlock
    Then the url should match "functional-testing/Logging-SP/acs"
    And the log should not contain a record matching "/would be rejected/"

  Scenario: The signature methods of a received Response are logged
    When I log in at "Logging-SP"
    And I pass through EngineBlock
    And I pass through the IdP
    Then the log should contain a record matching "/^Received Response from Issuer .+ with Response signature method .+ and Assertion signature method /"

  Scenario: A valid voluntary signature is not reported
    Given SP "Logging-SP" signs its requests voluntarily
    When I log in at "Logging-SP"
    And I pass through EngineBlock
    And I pass through the IdP
    And I give my consent
    And I pass through EngineBlock
    Then the url should match "functional-testing/Logging-SP/acs"
    And the log should not contain a record matching "/would be rejected/"

  Scenario: A voluntary signature that cannot be verified is reported, and the login continues
    Given SP "Logging-SP" signs its requests voluntarily
    And SP "Logging-SP" has no certificate in Manage
    When I log in at "Logging-SP"
    And I pass through EngineBlock
    And I pass through the IdP
    And I give my consent
    And I pass through EngineBlock
    Then the url should match "functional-testing/Logging-SP/acs"
    And the log should contain a record matching "/^Voluntarily signed AuthnRequest from Issuer .+ would be rejected when signatures are enforced: no certificate is configured/"

  Scenario: An unexpected Destination is reported, and the login continues
    Given SP "Logging-SP" sends its AuthnRequest with Destination "https://engine.dev.openconext.local/authentication/idp/single-sign-on?unexpected=1"
    When I log in at "Logging-SP"
    And I pass through EngineBlock
    And I pass through the IdP
    And I give my consent
    And I pass through EngineBlock
    Then the url should match "functional-testing/Logging-SP/acs"
    And the log should contain a record matching "/^AuthnRequest from Issuer .+ would be rejected when Destination is enforced: the Destination .+unexpected=1/"
