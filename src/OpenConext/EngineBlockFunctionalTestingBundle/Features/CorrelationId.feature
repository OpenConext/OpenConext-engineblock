Feature:
  In order to trace a complete authentication flow across log entries
  As a SURF operator
  I need a single correlation_id to appear in every log record belonging to the same SAML flow

  Background:
    Given an EngineBlock instance on "dev.openconext.local"
    And no registered SPs
    And no registered Idps
    And a Service Provider named "CorrId-SP"

  Scenario: A user authenticating via the WAYF completes the full four-leg flow
    Given an Identity Provider named "CorrId-IdP-A"
    And an Identity Provider named "CorrId-IdP-B"
    When I log in at "CorrId-SP"
    And I select "CorrId-IdP-A" on the WAYF
    And I pass through EngineBlock
    And I pass through the IdP
    And I give my consent
    And I pass through EngineBlock
    Then the url should match "functional-testing/CorrId-SP/acs"
    And the log should contain multiple distinct request_ids
    And the following log messages should have a correlation_id:
      | message                                                                                                   |
      | Multiple candidate IdPs: redirecting to WAYF                                                              |
      | Done calling service 'singleSignOnService'                                                                |
      | Done calling service 'continueToIdp'                                                                      |
      | /Received Assertion from Issuer .*/                                                                       |
      | /SP is not configured for MFA for IdP, or for transparant AuthnContext, skipping validation .*/           |
      | Verifying if schacHomeOrganization is allowed by configured IdP shibmd:scopes                             |
      | No shibmd:scope found in the IdP metadata, not verifying schacHomeOrganization                            |
      | Verifying if eduPersonPrincipalName is allowed by configured IdP shibmd:scopes                            |
      | No shibmd:scope found in the IdP metadata, not verifying eduPersonPrincipalName                           |
      | Verifying if subject-id is allowed by configured IdP shibmd:scopes                                        |
      | No shibmd:scope found in the IdP metadata, not verifying subject-id                                       |
      | /No Attribute Aggregation for .*/                                                                         |
      | /No SBS interrupt for serviceProvider.*/                                                                  |
      | StepupDecision: determine highest LoA                                                                     |
      | StepupDecision: no level set, no Stepup required                                                          |
      | Handle Consent authentication callout                                                                     |
      | Using internal binding for destination /authentication/idp/provide-consent                                |
      | Calling service 'provideConsentService'                                                                   |
      | Done calling service 'provideConsentService'                                                              |
      | Done calling service 'assertionConsumerService'                                                           |
      | /Using internal binding for destination https:\/\/engine.dev.openconext.local\/authenticati.*/            |
      | Calling service 'processedAssertionConsumerService'                                                       |
      | /No ARP available for https:\/\/engine.dev.openconext.local\/functional-testing\/CorrId-SP\/metadata. .*/ |
      | Executing the ApplyTrustedProxyBehavior output filter                                                     |
      | Executing the AddIdentityAttributes output filter                                                         |
      | Resolving a persistent nameId                                                                             |
      | Setting the NameId on the Assertion                                                                       |
      | Adding the EduPersonTargetedId on the Assertion                                                           |
      | /Attribute Denormalization: Adding alias 'urn:oid:0.9.2342.19200300.100.1.1' .*/                          |
      | /Attribute Denormalization: Adding alias 'urn:oid:1.3.6.1.4.1.25178.1.2.9' for .*/                        |
      | /Attribute Denormalization: Adding alias 'urn:oid:1.3.6.1.4.1.5923.1.1.1.10' for .*/                      |
      | HTTP-Post: Sending Message                                                                                |
      | Done calling service 'processedAssertionConsumerService'                                                  |
      | Done calling service 'processConsentService'                                                              |

  Scenario: A user authenticating without the WAYF completes the full flow
    Given an Identity Provider named "CorrId-IdP-Only"
    When I log in at "CorrId-SP"
    And I pass through EngineBlock
    And I pass through the IdP
    And I give my consent
    And I pass through EngineBlock
    Then the url should match "functional-testing/CorrId-SP/acs"
#    And I dump the log records
    And the following log messages should have a correlation_id:
      | message                                                                                              |
      | HTTP-Post: Sending Message                                                                           |
      | Done calling service 'singleSignOnService'                                                           |
      | /SP is not configured for MFA for IdP, or for transparant AuthnContext, skipping validation of .*/   |
      | Verifying if schacHomeOrganization is allowed by configured IdP shibmd:scopes                        |
      | No shibmd:scope found in the IdP metadata, not verifying schacHomeOrganization                       |
      | Verifying if eduPersonPrincipalName is allowed by configured IdP shibmd:scopes                       |
      | No shibmd:scope found in the IdP metadata, not verifying eduPersonPrincipalName                      |
      | Verifying if subject-id is allowed by configured IdP shibmd:scopes                                   |
      | No shibmd:scope found in the IdP metadata, not verifying subject-id                                  |
      | /No Attribute Aggregation for https:\/\/engine.dev.openconext.local\/functional-testing\/CorrId-S.*/ |
      | /No SBS interrupt for serviceProvider: https:\/\/engine.dev.openconext.local\/functional-testin.*/   |
      | StepupDecision: determine highest LoA                                                                |
      | StepupDecision: no level set, no Stepup required                                                     |
      | Handle Consent authentication callout                                                                |
      | Using internal binding for destination /authentication/idp/provide-consent                           |
      | Calling service 'provideConsentService'                                                              |
      | Done calling service 'provideConsentService'                                                         |
      | Done calling service 'assertionConsumerService'                                                      |
      | /Using internal binding for destination.*/                                                           |
      | Calling service 'processedAssertionConsumerService'                                                  |
      | /No ARP available for https:\/\/engine.dev.openconext.local\/functional-testing\/CorrId-SP\/metadata. */  |
      | Executing the ApplyTrustedProxyBehavior output filter                                                |
      | Executing the AddIdentityAttributes output filter                                                    |
      | Resolving a persistent nameId                                                                        |
      | Setting the NameId on the Assertion                                                                  |
      | Adding the EduPersonTargetedId on the Assertion                                                      |
      | /Attribute Denormalization: Adding alias 'urn:oid:0.9.2342.19200300.100.1.1'*/                       |
      | /Attribute Denormalization: Adding alias 'urn:oid:1.3.6.1.4.1.25178.1.2.9' f*/                       |
      | /Attribute Denormalization: Adding alias 'urn:oid:1.3.6.1.4.1.5923.1.1.1.10' */                      |
      | login granted                                                                                        |
      | HTTP-Post: Sending Message                                                                           |
      | Done calling service 'processedAssertionConsumerService'                                             |
      | Done calling service 'processConsentService'                                                         |

  Scenario: A user completing a Stepup flow has a single correlation_id across all log entries
    Given the SP "CorrId-SP" requires Stepup LoA "http://dev.openconext.local/assurance/loa2"
    And an Identity Provider named "CorrId-IdP"
    When I log in at "CorrId-SP"
    And I pass through EngineBlock
    And I pass through the IdP
    And Stepup will successfully verify a user
    And I give my consent
    And I pass through EngineBlock
    Then the url should match "functional-testing/CorrId-SP/acs"
    And the log should contain multiple distinct request_ids
    And the following log messages should have a correlation_id:
      | message                                            |
      | Handle Stepup authentication callout               |
      | Handled Stepup authentication callout successfully |

  Scenario: A user completing an SRAM interrupt flow has a single correlation_id across all log entries
    Given the SP "CorrId-SP" requires SRAM collaboration
    And feature "eb.feature_enable_sram_interrupt" is enabled
    And the sbs server will trigger the "interrupt" authz flow when called
    And the sbs server will return valid attributes
    And an Identity Provider named "CorrId-IdP-SRAM"
    When I log in at "CorrId-SP"
    And I pass through EngineBlock
    And I pass through the IdP
    And I pass through SBS
    And I give my consent
    And I pass through EngineBlock
    Then the url should match "functional-testing/CorrId-SP/acs"
    And the log should contain multiple distinct request_ids
    And the following log messages should have a correlation_id:
      | message                                     |
      | Handle SRAM interrupt callout               |
      | Done calling service 'SramInterruptService' |

  @functional
  Scenario: Two concurrent authentication flows each complete independently
    Given SP "CorrId-SP" uses a new AuthnRequest ID for every login
    And no user has given consent yet
    And an Identity Provider named "CorrId-IdP-A"
    And an Identity Provider named "CorrId-IdP-B"
    And the IdP "CorrId-IdP-A" sends attribute "urn:mace:dir:attribute-def:uid" with value "uid-a"
    And the IdP "CorrId-IdP-A" sends attribute "urn:mace:terena.org:attribute-def:schacHomeOrganization" with value "a.example.org"
    And the IdP "CorrId-IdP-B" sends attribute "urn:mace:dir:attribute-def:uid" with value "uid-b"
    And the IdP "CorrId-IdP-B" sends attribute "urn:mace:terena.org:attribute-def:schacHomeOrganization" with value "b.example.org"
    When I open 2 browser tabs identified by "Tab-A, Tab-B"
    And I switch to "Tab-A"
    And I log in at "CorrId-SP"
    And I remember the AuthnRequest ID on the WAYF as "A"
    And I select "CorrId-IdP-A" on the WAYF
    And I switch to "Tab-B"
    And I log in at "CorrId-SP"
    And I remember the AuthnRequest ID on the WAYF as "B"
    And I select "CorrId-IdP-B" on the WAYF
    And I pass through the IdP
    And I give my consent
    Then the url should match "functional-testing/CorrId-SP/acs"
    And the response should match xpath '/samlp:Response/saml:Assertion/saml:AttributeStatement/saml:Attribute[@Name="urn:mace:dir:attribute-def:uid"]/saml:AttributeValue[text()="uid-b"]'
    And I remember the InResponseTo of the SAML response as "B"
    When I switch to "Tab-A"
    And I pass through the IdP
    And I give my consent
    Then the url should match "functional-testing/CorrId-SP/acs"
    And the response should match xpath '/samlp:Response/saml:Assertion/saml:AttributeStatement/saml:Attribute[@Name="urn:mace:dir:attribute-def:uid"]/saml:AttributeValue[text()="uid-a"]'
    And I remember the InResponseTo of the SAML response as "A"
    And the remembered InResponseTo values "A" and "B" should be different IDs of received AuthnRequests
    And the response remembered as "A" should answer the AuthnRequest remembered on the WAYF as the same name
    And the response remembered as "B" should answer the AuthnRequest remembered on the WAYF as the same name
    And there should be 2 login granted log records
    And every login granted log record should have its own correlation_id
    And the login grant log with user id "urn:collab:person:a.example.org:uid-a" should be for SP "CorrId-SP" and IdP "CorrId-IdP-A"
    And the login grant log with user id "urn:collab:person:b.example.org:uid-b" should be for SP "CorrId-SP" and IdP "CorrId-IdP-B"
