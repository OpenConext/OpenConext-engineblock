Feature: A service provider can only authenticate with an identity provider in the same workflow state

  Background:
    Given an EngineBlock instance on "dev.openconext.local"
      And an Identity Provider named "Workflow-IdP"
      And a Service Provider named "Workflow-SP"
      And SP "Workflow-SP" does not require consent

  Scenario Outline: A matching IdP can authenticate the user at the SP
    Given SP "Workflow-SP" is using workflow state "<state>"
      And IdP "Workflow-IdP" is using workflow state "<state>"
     When I log in at "Workflow-SP"
      And I pass through EngineBlock
      And I pass through the IdP
      And I pass through EngineBlock
     Then the url should match "/functional-testing/Workflow-SP/acs"
      And the response should match xpath '/samlp:Response/samlp:Status/samlp:StatusCode[@Value="urn:oasis:names:tc:SAML:2.0:status:Success"]'

    Examples:
      | state        |
      | prodaccepted |
      | testaccepted |

  Scenario Outline: Login stops when the only IdP has a different workflow state
    Given SP "Workflow-SP" is using workflow state "<spState>"
      And IdP "Workflow-IdP" is using workflow state "<idpState>"
     When I log in at "Workflow-SP"
     Then I should see "No organisations found"

    Examples:
      | spState      | idpState     |
      | prodaccepted | testaccepted |
      | testaccepted | prodaccepted |
