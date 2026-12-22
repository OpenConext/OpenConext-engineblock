Feature:
  In order to support step-up authentication
  As EngineBlock
  I want to support step-up authentication by utilizing the Stepup Gateway SFO capabilities

  Background:
    Given an EngineBlock instance on "dev.openconext.local"
      And no registered SPs
      And no registered Idps
      And an Identity Provider named "SSO-IdP"
      And a Service Provider named "SSO-SP"
      And an Identity Provider named "Dummy-IdP"
      And a Service Provider named "Dummy-SP"
      And a Service Provider named "Proxy-SP"

  Scenario: Stepup authentication should be supported if set through SP configuration
    Given the SP "SSO-SP" requires Stepup LoA "http://dev.openconext.local/assurance/loa2"
    When I log in at "SSO-SP"
      And I select "SSO-IdP" on the WAYF
      And I pass through EngineBlock
      And I pass through the IdP
      And Stepup will successfully verify a user
      And I give my consent
      And I pass through EngineBlock
    Then the url should match "/functional-testing/SSO-SP/acs"

  Scenario: LoA 1.5 (self-asserted token) should be supported
     Given the SP "SSO-SP" requires Stepup LoA "http://dev.openconext.local/assurance/loa1_5"
      When I log in at "SSO-SP"
       And I select "SSO-IdP" on the WAYF
       And I pass through EngineBlock
       And I pass through the IdP
       And Stepup will successfully verify a user
       And I give my consent
       And I pass through EngineBlock
      Then the url should match "/functional-testing/SSO-SP/acs"

    Scenario: Stepup authentication should be supported if set through IdP configuration mapping
      Given the IdP "SSO-IdP" requires Stepup LoA "http://dev.openconext.local/assurance/loa2" for SP "SSO-SP"
      When I log in at "SSO-SP"
        And I select "SSO-IdP" on the WAYF
        And I pass through EngineBlock
        And I pass through the IdP
        And Stepup will successfully verify a user
        And I give my consent
        And I pass through EngineBlock
      Then the url should match "/functional-testing/SSO-SP/acs"

    Scenario: Stepup authentication should be supported if set through both IdP and SP
      Given the IdP "SSO-IdP" requires Stepup LoA "http://dev.openconext.local/assurance/loa2" for SP "SSO-SP"
        And the SP "SSO-SP" requires Stepup LoA "http://dev.openconext.local/assurance/loa3"
      When I log in at "SSO-SP"
        And I select "SSO-IdP" on the WAYF
        And I pass through EngineBlock
        And I pass through the IdP
        And Stepup will successfully verify a user
        And I give my consent
        And I pass through EngineBlock
      Then the url should match "/functional-testing/SSO-SP/acs"

    Scenario: Stepup authentication should be supported if set through PDP
      Given SP "SSO-SP" requires a policy enforcement decision
        And pdp gives a stepup obligation response for "http://dev.openconext.local/assurance/loa3"
      When I log in at "SSO-SP"
        And I select "SSO-IdP" on the WAYF
        And I pass through EngineBlock
        And I pass through the IdP
        And Stepup will successfully verify a user
        And I give my consent
        And I pass through EngineBlock
      Then the url should match "/functional-testing/SSO-SP/acs"

    Scenario: Stepup authentication should be supported if set through SP AuthnRequest
      Given SP "SSO-SP" requests LoA "http://dev.openconext.local/assurance/loa3"
      When I log in at "SSO-SP"
        And I select "SSO-IdP" on the WAYF
        And I pass through EngineBlock
        And I pass through the IdP
        And Stepup will successfully verify a user
        And I give my consent
        And I pass through EngineBlock
      Then the url should match "/functional-testing/SSO-SP/acs"

    Scenario: Stepup authentication is forced when coin:stepup:forceauthn is configured for the SP
      Given SP "SSO-SP" requests LoA "http://dev.openconext.local/assurance/loa3"
      And the SP "SSO-SP" forces stepup authentication
      When I log in at "SSO-SP"
      And I select "SSO-IdP" on the WAYF
      And I pass through EngineBlock
      And I pass through the IdP
     Then the received AuthnRequest should match xpath '/samlp:AuthnRequest[@ForceAuthn="true"]'

    Scenario: Stepup authentication is NOT forced when coin:stepup:forceauthn is not configured for the SP
      Given SP "SSO-SP" requests LoA "http://dev.openconext.local/assurance/loa3"
      When I log in at "SSO-SP"
      And I select "SSO-IdP" on the WAYF
      And I pass through EngineBlock
      And I pass through the IdP
     Then the received AuthnRequest should not match xpath '/samlp:AuthnRequest[@ForceAuthn="true"]'

  Scenario: LoA 1 is allowed, but refrains from doing a step up callout
      Given SP "SSO-SP" requests LoA "http://dev.openconext.local/assurance/loa1"
      When I log in at "SSO-SP"
        And I select "SSO-IdP" on the WAYF
        And I pass through EngineBlock
        And I pass through the IdP
        And I give my consent
        And I pass through EngineBlock
      Then the url should match "/functional-testing/SSO-SP/acs"

    Scenario: If stepup is not used we should still go through consent
      When I log in at "Dummy-SP"
        And I select "Dummy-IdP" on the WAYF
        And I pass through EngineBlock
        And I pass through the IdP
        And I give my consent
        And I pass through EngineBlock
      Then the url should match "/functional-testing/Dummy-SP/acs"

    Scenario: Stepup authentication should handle stepup if LoA level is not met but no token is allowed
      Given the SP "SSO-SP" requires Stepup LoA "http://dev.openconext.local/assurance/loa2"
        And the SP "SSO-SP" allows no Stepup token
      When I log in at "SSO-SP"
        And I select "SSO-IdP" on the WAYF
        And I pass through EngineBlock
        And I pass through the IdP
        And Stepup will fail if the LoA can not be given
        And I give my consent
        And I pass through EngineBlock
      Then the url should match "/functional-testing/SSO-SP/acs"

    Scenario: Stepup authentication should show exception when LoA level is not met
      Given the SP "SSO-SP" requires Stepup LoA "http://dev.openconext.local/assurance/loa2"
      When I log in at "SSO-SP"
        And I select "SSO-IdP" on the WAYF
        And I pass through EngineBlock
        And I pass through the IdP
        And Stepup will fail if the LoA can not be given
      Then I should see "Error - No suitable token found"
        And the url should match "/feedback/stepup-callout-unmet-loa"
        And the response status code should be 400
        And I should see ART code "36882"

    Scenario: User can click back button on error page after failing StepUp
       Given the SP "SSO-SP" requires Stepup LoA "http://dev.openconext.local/assurance/loa2"
        When I log in at "SSO-SP"
         And I select "SSO-IdP" on the WAYF
         And I pass through EngineBlock
         And I pass through the IdP
         And Stepup will fail if the LoA can not be given
        Then I should see "Error - No suitable token found"
         And the url should match "/feedback/stepup-callout-unmet-loa"
         And the response status code should be 400
        Then I click the return to SP button
         And the response should contain 'urn:oasis:names:tc:SAML:2.0:status:Responder'
         And the response should contain 'urn:oasis:names:tc:SAML:2.0:status:NoAuthnContext'
         And the response should contain '(No message provided)'

    Scenario: Stepup authentication should show exception when user does cancel
      Given the SP "SSO-SP" requires Stepup LoA "http://dev.openconext.local/assurance/loa2"
      When I log in at "SSO-SP"
        And I select "SSO-IdP" on the WAYF
        And I pass through EngineBlock
        And I pass through the IdP
        And Stepup will fail as the user cancelled
      Then I should see "Error - Logging in cancelled"
        And the url should match "/feedback/stepup-callout-user-cancelled"
        And the response status code should be 400
        And I should see ART code "98872"

    Scenario: Stepup authentication should show exception when an unknown status is returned
      Given the SP "SSO-SP" requires Stepup LoA "http://dev.openconext.local/assurance/loa2"
      When I log in at "SSO-SP"
        And I select "SSO-IdP" on the WAYF
        And I pass through EngineBlock
        And I pass through the IdP
        And Stepup will fail on unknown invalid status
      Then I should see "Error - Unknown strong authentication failure"
        And the url should match "/feedback/stepup-callout-unknown"
        And the response status code should be 400
        And I should see ART code "15381"

    # Trusted proxy logic
    Scenario: Step-up authentication should be requested for the proxied SP when using a trusted proxy setup and if configured in the proxied SP
      Given the SP "SSO-SP" requires Stepup LoA "http://dev.openconext.local/assurance/loa2"
        And SP "Proxy-SP" is authenticating for SP "SSO-SP"
        And SP "Proxy-SP" is a trusted proxy
        And SP "Proxy-SP" signs its requests
      When I log in at "Proxy-SP"
        And I select "SSO-IdP" on the WAYF
        And I pass through EngineBlock
        And I pass through the IdP
        And Stepup will successfully verify a user
        And I give my consent
        And I pass through EngineBlock
      Then the url should match "/functional-testing/Proxy-SP/acs"

    Scenario: Stepup authentication should succeed for the proxied SP when using a trusted proxy setup, if LoA level is not met but when no token is allowed is configured in the proxied SP
      Given the SP "SSO-SP" requires Stepup LoA "http://dev.openconext.local/assurance/loa2"
        And the SP "SSO-SP" allows no Stepup token
        And SP "Proxy-SP" is authenticating for SP "SSO-SP"
        And SP "Proxy-SP" is a trusted proxy
        And SP "Proxy-SP" signs its requests
      When I log in at "Proxy-SP"
        And I select "SSO-IdP" on the WAYF
        And I pass through EngineBlock
        And I pass through the IdP
        And Stepup will fail if the LoA can not be given
        And I give my consent
        And I pass through EngineBlock
      Then the url should match "/functional-testing/Proxy-SP/acs"

  Scenario: Step-up ForceAuthn should be requested for the proxied SP when using a trusted proxy setup and if configured in the proxied SP
    Given the SP "SSO-SP" requires Stepup LoA "http://dev.openconext.local/assurance/loa2"
    And the SP "SSO-SP" forces stepup authentication
    And SP "Proxy-SP" is authenticating for SP "SSO-SP"
    And SP "Proxy-SP" is a trusted proxy
    And SP "Proxy-SP" signs its requests
    When I log in at "Proxy-SP"
    And I select "SSO-IdP" on the WAYF
    And I pass through EngineBlock
    And I pass through the IdP
    Then the received AuthnRequest should match xpath '/samlp:AuthnRequest[@ForceAuthn="true"]'

  Scenario: Step-up ForceAuthn should not be requested for the proxied SP when using a trusted proxy setup and if configured in the proxied SP
    Given the SP "SSO-SP" requires Stepup LoA "http://dev.openconext.local/assurance/loa2"
    And SP "Proxy-SP" is authenticating for SP "SSO-SP"
    And SP "Proxy-SP" is a trusted proxy
    And SP "Proxy-SP" signs its requests
    When I log in at "Proxy-SP"
    And I select "SSO-IdP" on the WAYF
    And I pass through EngineBlock
    And I pass through the IdP
    Then the received AuthnRequest should not match xpath '/samlp:AuthnRequest[@ForceAuthn="true"]'

    Scenario: Stepup authentication should fail when stepup is misconfigured
      Given the SP "SSO-SP" requires Stepup LoA "http://typo-in-config.org/assurance/laos3"
      When I log in at "SSO-SP"
        And I select "SSO-IdP" on the WAYF
        And I pass through EngineBlock
        And I pass through the IdP
      Then I should see "Error - An error occurred"

    Scenario: Stepup authentication should fail when LoA 3 is requested, but LoA 2 is provided
      Given the SP "SSO-SP" requires Stepup LoA "http://dev.openconext.local/assurance/loa3"
      When I log in at "SSO-SP"
        And I select "SSO-IdP" on the WAYF
        And I pass through EngineBlock
        And I pass through the IdP
        # This should not happen, GW would normally return an unmet loa error response. But a misconfigured stepup
        # provider, or a malicious login attempt should not cause EngineBlock to fully trust the gatway but verify the
        # returned LoA level
        And Stepup will successfully verify a user with a LoA 2 token
      Then I should see "Error - An error occurred"
        And the url should match "/feedback/unknown-error"

  Scenario: Stepup authentication should be fail when insufficient LoA is provided when LoA set through SP AuthnRequest
     Given SP "SSO-SP" requests LoA "http://dev.openconext.local/assurance/loa3"
      When I log in at "SSO-SP"
       And I select "SSO-IdP" on the WAYF
       And I pass through EngineBlock
       And I pass through the IdP
       And Stepup will successfully verify a user with a LoA 2 token
      Then I should see "Error - An error occurred"
       And the url should match "/feedback/unknown-error"

  Scenario: Stepup authentication should pass user attributes when configured
    Given feature "eb.stepup.send_user_attributes" is enabled
      And the IdP "SSO-IdP" sends attribute "urn:mace:dir:attribute-def:mail" with value "j.doe@institution-a.example.org"
      And SP "SSO-SP" requests LoA "http://dev.openconext.local/assurance/loa3"
    When I log in at "SSO-SP"
      And I select "SSO-IdP" on the WAYF
      And I pass through EngineBlock
      And I pass through the IdP
    Then the received AuthnRequest should match xpath '/samlp:AuthnRequest/samlp:Extensions/gssp:UserAttributes/saml:Attribute[@Name="urn:mace:dir:attribute-def:mail"]/saml:AttributeValue[text()="j.doe@institution-a.example.org"]'

  Scenario: Stepup authentication should not pass user attributes when feature is disabled
    Given feature "eb.stepup.send_user_attributes" is disabled
      And the IdP "SSO-IdP" sends attribute "urn:mace:dir:attribute-def:mail" with value "j.doe@institution-a.example.org"
      And SP "SSO-SP" requests LoA "http://dev.openconext.local/assurance/loa3"
    When I log in at "SSO-SP"
      And I select "SSO-IdP" on the WAYF
      And I pass through EngineBlock
      And I pass through the IdP
    Then the received AuthnRequest should not match xpath '/samlp:AuthnRequest/samlp:Extensions/gssp:UserAttributes/saml:Attribute[@Name="urn:mace:dir:attribute-def:mail"]/saml:AttributeValue[text()="j.doe@institution-a.example.org"]'

  Scenario: Stepup authentication should pass user attributes when configured even if an ARP is configured
    Given feature "eb.stepup.send_user_attributes" is enabled
      And the IdP "SSO-IdP" sends attribute "urn:mace:dir:attribute-def:mail" with value "j.doe@institution-a.example.org"
      And SP "SSO-SP" requests LoA "http://dev.openconext.local/assurance/loa3"
      And SP "SSO-SP" allows no attributes
    When I log in at "SSO-SP"
      And I select "SSO-IdP" on the WAYF
      And I pass through EngineBlock
      And I pass through the IdP
    Then the received AuthnRequest should match xpath '/samlp:AuthnRequest/samlp:Extensions/gssp:UserAttributes/saml:Attribute[@Name="urn:mace:dir:attribute-def:mail"]/saml:AttributeValue[text()="j.doe@institution-a.example.org"]'

  Scenario: The Stepup gateway receives the IdP mail while the SP, which allows no attributes, never receives it
    Given feature "eb.stepup.send_user_attributes" is enabled
      And no user has given consent yet
      And the IdP "SSO-IdP" sends attribute "urn:mace:dir:attribute-def:mail" with value "j.doe@institution-a.example.org"
      And SP "SSO-SP" requests LoA "http://dev.openconext.local/assurance/loa3"
      And SP "SSO-SP" allows no attributes
    When I log in at "SSO-SP"
      And I select "SSO-IdP" on the WAYF
      And I pass through EngineBlock
      And I pass through the IdP
    Then the received AuthnRequest should match xpath '/samlp:AuthnRequest/samlp:Extensions/gssp:UserAttributes/saml:Attribute[@Name="urn:mace:dir:attribute-def:mail"]/saml:AttributeValue[text()="j.doe@institution-a.example.org"]'
    When Stepup will successfully verify a user
      And I give my consent
      And I pass through EngineBlock
    Then the url should match "/functional-testing/SSO-SP/acs"
      And the SAML response should be a regular response to the AuthnRequest of SP "SSO-SP"
      And the response should not match xpath '/samlp:Response/saml:Assertion/saml:AttributeStatement/saml:Attribute[@Name="urn:mace:dir:attribute-def:mail"]'
      And the response should not match xpath '/samlp:Response/saml:Assertion/saml:AttributeStatement/saml:Attribute[@Name="urn:oid:0.9.2342.19200300.100.1.3"]'
      And the response should not contain 'j.doe@institution-a.example.org'
      And there should be 1 login granted log record

  Scenario: The Stepup gateway receives the original IdP mail while the SP only receives the value its attribute manipulation substituted
    Given feature "eb.stepup.send_user_attributes" is enabled
      And no user has given consent yet
      And the IdP "SSO-IdP" sends attribute "urn:mace:dir:attribute-def:mail" with value "j.doe@institution-a.example.org"
      And SP "SSO-SP" requests LoA "http://dev.openconext.local/assurance/loa3"
      And SP "SSO-SP" allows an attribute named "urn:mace:dir:attribute-def:mail"
      And SP "SSO-SP" has the following Attribute Manipulation:
        """
        $attributes['urn:mace:dir:attribute-def:mail'] = array('replaced@sp.example.org');
        """
    When I log in at "SSO-SP"
      And I select "SSO-IdP" on the WAYF
      And I pass through EngineBlock
      And I pass through the IdP
    Then the received AuthnRequest should match xpath '/samlp:AuthnRequest/samlp:Extensions/gssp:UserAttributes/saml:Attribute[@Name="urn:mace:dir:attribute-def:mail"]/saml:AttributeValue[text()="j.doe@institution-a.example.org"]'
      And the received AuthnRequest should not match xpath '//saml:AttributeValue[text()="replaced@sp.example.org"]'
    When Stepup will successfully verify a user
      And I give my consent
      And I pass through EngineBlock
    Then the url should match "/functional-testing/SSO-SP/acs"
      And the SAML response should be a regular response to the AuthnRequest of SP "SSO-SP"
      And the response should match xpath '/samlp:Response/saml:Assertion/saml:AttributeStatement/saml:Attribute[@Name="urn:mace:dir:attribute-def:mail"]/saml:AttributeValue[text()="replaced@sp.example.org"]'
      And the response should not contain 'j.doe@institution-a.example.org'
      And there should be 1 login granted log record
