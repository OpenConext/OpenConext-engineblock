---
sessionId: session-261130-152712-lnjh
---

# Problem Description

> This section explains **why** this change is needed. The sections after it (Requirements, Technical Design, Testing, Delivery Steps) explain **how** it is fixed. All code references are checked against HEAD `d7c680699`. Line numbers are approximate; use the method names.

### Summary
EngineBlock's Stepup assertion consumer (`/authentication/stepup/consume-assertion`, `EngineBlock_Corto_Module_Service_StepupAssertionConsumer`) accepts a SAML response with status `Responder/NoPassive` **without any signature verification**, and it then treats that response as a successful Stepup authentication. Any `<Assertion>` inside that unsigned response is trusted. The `AuthnContextClassRef` (the LoA) is copied from it into the stored login, and that stored login is later signed by EngineBlock and sent to the SP.

As a result, an authenticated user who is asked to do Stepup (second-factor authentication) can skip it. They forge a response "from" the Stepup Gateway themselves and claim any LoA, for example LoA3, without having or using a second factor.

### Background: how the Stepup callout works
1. A user logs in at an SP through EngineBlock. The IdP sends its signed response to the regular ACS (`AssertionConsumer`). EngineBlock runs its input filters on it.
2. If the SP, the IdP or a PDP obligation requires a higher Level of Assurance (LoA2/LoA3), EngineBlock stores the IdP response as the `STEP_STEPUP` step in the processing state (`ProcessingStateHelper`). It then sends the browser to the Stepup Gateway with an `AuthnRequest`. That request contains:
   - the user's NameID as `<Subject>`
   - the required LoA as `RequestedAuthnContext`
   - an `ID` that the Gateway must echo back as `InResponseTo`
3. The Gateway authenticates the user's second factor (SFO flow). It then POSTs a response back through the browser to the Stepup ACS:
   - **Success:** a signed response whose assertion carries the reached LoA in `AuthnContextClassRef`.
   - **Error:** an unsigned error response, either `Responder/AuthnFailed` with message `Authentication cancelled by user`, or `Responder/NoAuthnContext` when the user has no suitable token.
4. `StepupAssertionConsumer::serve` then does the following:
   - checks the response
   - checks that the received LoA meets the requirement (`verifyReceivedLoa`)
   - writes the received LoA into the `AuthnContextClassRef` of the **stored IdP response** (`updateProcessingStateLoa`)
   - continues to SRAM or consent

   At the end of the chain EngineBlock signs that stored response and sends it to the SP. **The SP trusts the `AuthnContextClassRef` in it as proof that the user did the second factor.**

So the Stepup ACS is the security boundary for the LoA. The LoA the SP sees is exactly what the Stepup ACS accepts here.

### The vulnerable code path
**1. `Bindings::receiveResponse` returns NoPassive responses unverified.**
In `EngineBlock_Corto_Module_Bindings::receiveResponse` (`library/EngineBlock/Corto/Module/Bindings.php`), the SAML2 `Response\Processor::process` runs these steps in order:
1. `enforcePreconditions`: the status must be Success, and the Destination must match.
2. `verifySignature`
3. `processAssertions`

A non-success response fails at step 1 with `PreconditionNotMetException`. It never reaches the signature check. EngineBlock catches that exception (~l.417-434):
```php
$status = $sspResponse->getStatus();
if (isset($status['SubCode']) && $status['SubCode'] === Constants::STATUS_NO_PASSIVE) {
    // When a no passive response status was returned from the IdP, return the response back to the ACS
    return new EngineBlock_Saml2_ResponseAnnotationDecorator($sspResponse);
}
```
This is a **normal return**, not an exception. The returned object wraps the **raw, unverified** message, including any `<Assertion>` elements in it. The transparent MFA branch right after it (~l.446-456) also returns the raw message normally, with `setIsTransparentErrorResponse(true)`. Every other error status is thrown as `EngineBlock_Corto_Exception_ReceivedErrorStatusCode`.

Before that, `receiveResponse` only checks things the attacker can easily satisfy:
- An `Issuer` must be present and must be a known IdP. `_verifyKnownIdP` (~l.585) accepts the Stepup Gateway entity ID directly.
- `InResponseTo` must be present.
- `IssueInstant` must be within clock skew.
- `assertKnownIdPSigningKey` only checks a signing key if one is present.
- A missing Destination is filled in with the expected one.

This behaviour was added for the regular IdP flow (6.3.3, #890). There, an `isPassive` AuthnRequest may legitimately get an (often unsigned) NoPassive response from the IdP, and EngineBlock must pass that back to the SP.

**2. The Stepup ACS assumes "no exception" means "verified success".**
`StepupAssertionConsumer::serve` (~l.74-157) has two branches:
```php
try {
    $receivedResponse = $this->_server->getBindingsModule()->receiveResponse($serviceEntityId, $expectedDestination);
    $receivedRequest = $this->_server->getReceivedRequestFromResponse($receivedResponse);
    $this->verifyReceivedLoa($receivedRequest, $receivedResponse, $log);
    $receivedLoa = $this->_stepupGatewayCallOutHelper->getEbLoa($receivedResponse->getAssertion()->getAuthnContextClassRef());
    $this->updateProcessingStateLoa($receivedRequest, $receivedResponse, $receivedLoa);
} catch (EngineBlock_Corto_Exception_ReceivedErrorStatusCode $e) {
    $this->handleInvalidGatewayResponse($e, $log);   // only AuthnFailed (cancel) / NoAuthnContext (allow_no_token) continue
    ...
    $checkResponseSignature = false; // error responses from gateway are not signed
    // set LoA1
}
```
There is no check of the status, the transparent-error flag or whether the response was verified. A NoPassive response goes into the **success branch**:
- `getReceivedRequestFromResponse` finds the pending Stepup request by `InResponseTo`.
- `verifyReceivedLoa` reads `getAssertion()->getAuthnContextClassRef()` from the unsigned assertion and compares it with the required LoA. The attacker chooses this value, so the check always passes.
- The same unsigned value is converted with `getEbLoa` and written to the stored `STEP_STEPUP` response by `updateProcessingStateLoa`.

**3. The remaining checks don't stop it.**
- `checkResponseSignatureMethods` only checks the **algorithm of a signature that is present**. A missing signature is not an error.
- `verifyReceivedNameID` compares the Stepup NameID with the NameID that EngineBlock itself put in the Stepup `AuthnRequest`. The attacker can see that NameID in their own browser.
- The Issuer is not pinned to the Gateway. Here it actually *is* the Gateway entity ID, which is public metadata.
- There is no replay or one-time-use check on top of `InResponseTo`.

### Attack scenario
Preconditions:
- an account at any IdP connected to EngineBlock (PR:L)
- an SP, IdP or PDP rule that requires Stepup for that user

No second factor, no malicious IdP and no network position are needed.

1. The attacker logs in at the SP and the IdP. EngineBlock redirects their browser to the Stepup Gateway with an `AuthnRequest`.
2. The attacker reads from that request:
   - the `ID`
   - the `<Subject><NameID>`
   - the Stepup ACS URL
   - EngineBlock's Stepup SP entity ID
3. Instead of going to the Gateway, the attacker POSTs a hand-crafted, **unsigned** `samlp:Response` to `/authentication/stepup/consume-assertion`, with:
   - `Issuer` = the Stepup Gateway entity ID
   - `InResponseTo` = the `ID` from step 2
   - `Destination` = the Stepup ACS (or omitted)
   - a current `IssueInstant`
   - `Status` = `Responder` with `SubCode` = `urn:oasis:names:tc:SAML:2.0:status:NoPassive`
   - an unsigned `<Assertion>` with the NameID from step 2 and `AuthnContextClassRef` = the LoA3 identifier
4. EngineBlock accepts the response, records LoA3 in the stored login, continues to consent, signs the response and sends it to the SP with LoA3.

### Impact
- **Authentication bypass of the second factor and LoA escalation.** The SP receives an EngineBlock-signed assertion that states a LoA the user never reached, up to the highest configured LoA. Every SP and IdP that depends on Stepup through EngineBlock is affected, including PDP rules with LoA obligations.
- Integrity is high. Confidentiality is high for SPs that rely on LoA to protect sensitive data. Availability is not affected.
- **Likely affected versions:** since the NoPassive pass-through (6.3.3, #890) was combined with the Stepup LoA handling (6.0.0, #800). Plausibly ≥ 6.12, and still present in 7.3.x. Not confirmed per release.

### Why the regular IdP ACS is not affected
`EngineBlock_Corto_Module_Service_AssertionConsumer` checks the transparent-error flag and the NoPassive status **before** it reads anything else from the response (~l.106-111). For NoPassive it builds a **new** response with `createNoPassiveResponse`, using only the status and `InResponseTo`. The unverified assertion is never used, and the SP only gets a NoPassive error.

### Root cause
`receiveResponse()` has an implicit contract with three normal results:
1. a verified success
2. an unverified NoPassive message
3. an unverified transparent MFA error

It can also throw. The `ReceivedErrorStatusCode` exception carries the same raw message (`setResponse`, ~l.475). Callers have to work out for themselves which normal results they can trust. The regular ACS does this correctly. The Stepup ACS does not: it treats every normal return as a verified success. This is an EngineBlock design weakness, not a bug in the SAML2 library. The library fails closed, and EngineBlock deliberately catches that failure and **re-wraps the raw, untrusted message**.

So there are two problems, and the fix addresses both:
1. **At the source (`Bindings`):** untrusted content (assertions, signature, extensions) leaves `receiveResponse` at all, although no caller needs it. Fix: on every error exit, build a **new** response that copies only the error-status fields from the untrusted message.
2. **At the caller (Stepup ACS):** it doesn't check what kind of response it got. Fix: an allowlist of the responses it expects. Blocking only NoPassive (a denylist) would leave the transparent MFA return, and any future special case, trusted by default.

Either fix alone stops the reported attack, but only the combination fails closed on purpose. With only the `Bindings` fix, the Stepup ACS would still treat the (now empty) NoPassive response as a success, and the attack would only fail because `getAssertion()` happens to throw `RuntimeException('No assertions in response?')`.

### Related findings (not part of this fix)
- **Issuer not pinned on the Stepup ACS:** `_verifyKnownIdP` accepts any known IdP, so a response signed by any IdP (with the right Audience and Destination) would be accepted as a Stepup result. See **Parked: Issuer not pinned on the Stepup ACS** below.
- **`ProcessedAssertionConsumer`:** a separate, probably exploitable issue found while checking all callers of `receiveResponse()`. See **Parked: ProcessedAssertionConsumer** below.
- **Testing-bundle class used in production code:** `EngineBlock_Saml2_ResponseAnnotationDecorator::__unserialize` parses the stored XML with `OpenConext\EngineBlockFunctionalTestingBundle\Saml2\Response::fromXML`, a class from the functional testing bundle. Production code should not depend on that bundle. Not exploitable on its own and not part of this fix; pick it up as a separate clean-up.

# Requirements

### Overview & Goals
A SAML `NoPassive` response can reach the Stepup ACS (`/authentication/stepup/consume-assertion`) without any signature check, and it can still carry an `<Assertion>`. The Stepup ACS then reads the LoA from that unsigned assertion and stores it in the Stepup processing step. An authenticated attacker can use this to escalate their LoA (for example to LoA3) without doing a real Stepup authentication.

Goals, split into a **quick fix** (this delivery) and an **optional longer-term refactor** (later):

**Quick fix (layer 1, at the source):** `Bindings::receiveResponse` never hands out untrusted content. For every error exit (NoPassive return, transparent MFA return, `ReceivedErrorStatusCode::setResponse`), it returns a **newly built** response that contains only the error-status fields copied from the untrusted message. No assertions, no signature, no extensions, no raw XML.

**Quick fix (layer 2, at the caller):** switch the Stepup ACS from "reject the known-bad case (NoPassive)" to an **allowlist**. It accepts only the responses it expects and rejects everything else. The expected responses are:
1. A verified, successful response (`Status = Success`, no subcode, one signature-verified assertion).
2. Exactly two Gateway error responses, which have their own error path: `Responder/AuthnFailed` (user cancelled) and `Responder/NoAuthnContext` (only continues with `coin:stepup:allow_no_token`).

**Optional refactor (later, separate change):** make the difference between a verified response and an untrusted error response explicit in the type system, for example with a dedicated `EngineBlock_Saml2_UntrustedErrorResponse` type, so no caller can confuse them again.

Root cause: `Bindings::receiveResponse` re-wraps the raw unverified message on its error exits, and `StepupAssertionConsumer::serve` assumes that a normal return (no `ReceivedErrorStatusCode`) means verified and successful. Layer 1 removes the untrusted content. Layer 2 makes the ACS check its assumption explicitly instead of listing the bad statuses.

### Status of the analysis (re-validated against current code, HEAD `d7c680699`)
- None of the planned changes are implemented yet.
- `StepupAssertionConsumer.php` and `Bindings.php` are unchanged since the original analysis. The vulnerability is still present.

### Scope
**In scope (quick fix)**
- Rebuild error responses in `Bindings::receiveResponse` with only the error-status fields, at all three error exits.
- Allowlist guard in `StepupAssertionConsumer::serve`, directly after `receiveResponse`.
- Pin the existing error-path allowlist (`handleInvalidGatewayResponse`) with tests so that every status other than the two allowed ones stays rejected.
- Regression tests (PHPUnit + Behat) and a changelog entry.

**Optional, later (separate change, not needed for the security fix)**
- Typed untrusted error response (`EngineBlock_Saml2_UntrustedErrorResponse` or an `isVerified()` flag) and adapting the type hints of its consumers. See the optional delivery step.

**Out of scope**
- Changing the behaviour of the `NoAuthnContext` and `AuthnFailed` paths. They can only downgrade to LoA1, and only with `coin:stepup:allow_no_token`. Gateway error responses are unsigned by design.
- Issuer and InResponseTo hardening. The issuer gap is documented in the **Parked: Issuer not pinned on the Stepup ACS** section. Note: the copied `Issuer`, `InResponseTo` and `Status` of a rebuilt error response are still attacker-controlled; "sanitised" does not mean "trusted".
- Any change to the regular IdP `AssertionConsumer`. It already builds a fresh NoPassive response with `createNoPassiveResponse` and is safe.
- The separate `ProcessedAssertionConsumer` vulnerability. It is documented in the **Parked: ProcessedAssertionConsumer** section and is **not** part of this delivery. The `Bindings` change does not help there, because that issue is about replaying a validly signed success response.

### Functional Requirements
- A NoPassive, transparent MFA or other error response returned or thrown by `Bindings::receiveResponse` contains no assertions (plain or encrypted) and no signature. Its status (`Code`, `SubCode`, `Message`), `InResponseTo`, `Issuer`, `ID`, `IssueInstant` and `Destination` equal those of the received message.
- Any response that `receiveResponse` returns normally and that is not a plain `Success` is rejected with `EngineBlock_Corto_Exception_InvalidStepupCalloutResponse` and the existing feedback page. This covers an unsigned NoPassive (with or without an assertion), a transparent MFA error response, and any status with a subcode. The stored Stepup-step LoA stays unchanged.
- Any `ReceivedErrorStatusCode` other than `Responder/AuthnFailed` (user cancelled) and `Responder/NoAuthnContext` is rejected with `InvalidStepupCalloutResponse` (existing behaviour, now covered by tests).
- A regular signed Stepup success response still works.
- `NoAuthnContext` with `allow_no_token` still gives LoA1. `AuthnFailed` (user cancel) still shows the cancel page.
- An IdP NoPassive response on the regular ACS is still returned to the SP as NoPassive. A transparent MFA error is still passed back to the SP. The feedback page "back to SP" error response (`Feedback::getSamlFailedResponse`) still works.

### Non-Functional Requirements
- Security fix with no behavioural change for legitimate flows. No config or DB changes.

# Technical Design

### Current Implementation
- `library/EngineBlock/Corto/Module/Bindings.php::receiveResponse` (~l.410-434): `Response\Processor::process` throws `PreconditionNotMetException` for non-success responses, before any signature check. In the catch block, a `SubCode === Constants::STATUS_NO_PASSIVE` status returns `new EngineBlock_Saml2_ResponseAnnotationDecorator($sspResponse)`. This is the raw, unverified message and can contain `<Assertion>` elements.
- `library/EngineBlock/Corto/Module/Service/AssertionConsumer.php` (~l.106-111): safe. It only checks the status and builds a new response with `createNoPassiveResponse`.
- `library/EngineBlock/Corto/Module/Service/StepupAssertionConsumer.php::serve` (l.74-157): after `receiveResponse` (l.87) there is no NoPassive or non-success check. `verifyReceivedLoa` and l.97 read `getAssertion()->getAuthnContextClassRef()`. `updateProcessingStateLoa` writes that LoA to the stored Stepup step. `checkResponseSignatureMethods` only checks a signature that is present. A missing signature is not an error. `verifyReceivedNameID` only compares against the NameID EngineBlock itself sent, which the attacker knows.
- `EngineBlock_Saml2_ResponseAnnotationDecorator::getAssertion()` throws `RuntimeException('No assertions in response?')` when there are no assertions. `getStatus()` and `getAssertions()` delegate to the wrapped SAML2 `Response`.
- `EngineBlock_Corto_Exception_InvalidStepupCalloutResponse` already exists and is handled by `RedirectToFeedbackPageExceptionListener`.
- Three error exits in `Bindings::receiveResponse` wrap the raw `$sspResponse`: NoPassive (~l.431-434), transparent MFA (~l.451-456), and `$exception->setResponse(new EngineBlock_Saml2_ResponseAnnotationDecorator($sspResponse))` for `ReceivedErrorStatusCode` (~l.475).
- What the consumers of these error responses read:
  - `AssertionConsumer` NoPassive: `getStatus()` and `InResponseTo` (via `getReceivedRequestFromResponse`), then `createNoPassiveResponse`.
  - `AssertionConsumer` transparent MFA: `ProxyServer::createTransparentErrorResponse` (~l.770) copies only `getStatus()`.
  - Stepup ACS error path: the response on the exception, only to find the request by `InResponseTo`.
  - Feedback page: `ReceivedErrorStatusCode::setResponse` also stores it as `feedbackInfo['AuthnFailedResponse']`. `Feedback::getSamlFailedResponse` → `SamlResponseHelper::createAuthnFailedResponse` reads only `getIssuer()`, `getStatus()` and the decorator's `getOriginalIssuer()`. `getOriginalIssuer()` is never set at this point, so it is `null` today as well.
  - Session storage of the feedback info: `InvalidStepupCalloutResponse`, `InvalidStepupLoaLevel` and `UserCancelledStepupCallout` copy the feedback info (including `AuthnFailedResponse`). `ErrorReporter::storeSessionFeedback` → `FeedbackStateHelper::storeFeedbackInfo` writes it to the session. `EngineBlock_Saml2_ResponseAnnotationDecorator::__serialize` serialises the **whole** message with `toUnsignedXML()`, including any `<Assertion>` and extensions, and `__unserialize` parses that XML again on a later request. No direct exploit (only the attacker's own session, and the feedback page uses only issuer and status; the feedback table skips `AuthnFailedResponse`), but it means attacker-controlled XML is stored and re-parsed, and the attacker can inflate their own session. Layer 1 (rebuilding at the `setResponse(...)` exit) closes this too: the session then only holds status, `InResponseTo`, `Issuer`, `ID`, `IssueInstant` and `Destination`. This is a reason for layer 1 even outside the Stepup ACS.
  - Log lines: `ErrorReporter::buildLogContext` and `['result' => $e->getFeedbackInfo()]` in `handleInvalidGatewayResponse` include the decorator object. Its fields are private, so the usual Monolog normaliser most likely writes `{}`; the configured formatter has not been checked.

  No consumer needs the assertions, the signature, the extensions or the XML.

### Key Decisions
1. **Allowlist instead of denylist:** the Stepup ACS has exactly two ways to continue. (a) `receiveResponse` returns a verified success response. (b) `receiveResponse` throws `ReceivedErrorStatusCode` for `Responder/AuthnFailed` (cancelled by user) or `Responder/NoAuthnContext`. Anything else is rejected with `InvalidStepupCalloutResponse`. The status is not enumerated for rejection (no NoPassive special case).
2. **Success path is guarded explicitly:** a new private method `assertVerifiedSuccessResponse($response, $log)` is called directly after `receiveResponse`, before any other use of the response. It requires all of: `getStatus()['Code'] === Constants::STATUS_SUCCESS`, empty `SubCode`, `!isTransparentErrorResponse()`, and exactly one assertion in `getAssertions()`. The assertion is signature-verified because `Response\Processor::process` has run. Any other result logs a warning (status, InResponseTo) and throws `InvalidStepupCalloutResponse`.
3. **Error path already is an allowlist:** `handleInvalidGatewayResponse` accepts only `Responder/AuthnFailed` with message `Authentication cancelled by user` and `Responder/NoAuthnContext` with the empty-message constant. Every other `ReceivedErrorStatusCode` falls through to `InvalidStepupCalloutResponse`. This stays as is. The error path never reads an assertion; it only uses the response to find the request. We add a comment at `$checkResponseSignature = false` documenting this and the LoA1 downgrade limit, and pin the behaviour with tests.
4. **LoA code only after the guard:** `verifyReceivedLoa` and `updateProcessingStateLoa` (success path) are only reached with a response that passed the allowlist.
5. **Rebuild error responses at the source (`Bindings`):** a new private helper `createUntrustedErrorResponse(SAML2\Response $untrusted): EngineBlock_Saml2_ResponseAnnotationDecorator` builds a fresh `SAML2\Response` and copies only `Status` (`Code`, `SubCode`, `Message`), `InResponseTo`, `Issuer`, `ID`, `IssueInstant` and `Destination`. All three error exits use it. The transparent MFA exit still sets `setIsTransparentErrorResponse(true)` on the result. This keeps the existing return type (`EngineBlock_Saml2_ResponseAnnotationDecorator`), so no caller or type hint changes.
6. **Defense in depth, both layers kept:** layer 1 makes untrusted content unavailable to every caller, including future ones. Layer 2 makes the Stepup ACS reject unexpected responses on purpose, with a clear log line and the Stepup feedback page, instead of relying on `getAssertion()` throwing by accident.
7. **Typed untrusted response is deferred:** a separate type (or `isVerified()` flag) is the cleanest contract, but `getReceivedRequestFromResponse`, `createTransparentErrorResponse`, `ReceivedErrorStatusCode::setResponse` and `SamlResponseHelper::createAuthnFailedResponse` type-hint the decorator. That is a larger refactor, so it is an optional later step and not part of the quick security fix.

### Proposed Changes
- `StepupAssertionConsumer.php`: inside the `try`, immediately after `receiveResponse(...)` and before `getReceivedRequestFromResponse`, call `$this->assertVerifiedSuccessResponse($receivedResponse, $log)`. Sketch:
  ```php
  private function assertVerifiedSuccessResponse($response, LoggerInterface $log): void
  {
      $status = $response->getStatus();
      $isPlainSuccess = ($status['Code'] ?? null) === Constants::STATUS_SUCCESS
          && empty($status['SubCode'])
          && !$response->isTransparentErrorResponse()
          && count($response->getAssertions()) === 1;
      if (!$isPlainSuccess) {
          $log->warning('Unexpected response on Stepup ACS, rejecting', [...status, inResponseTo...]);
          throw new EngineBlock_Corto_Exception_InvalidStepupCalloutResponse('Unexpected response received from stepup gateway');
      }
  }
  ```
  The exception is not a `ReceivedErrorStatusCode`, so the downgrade `catch` is bypassed.
- `StepupAssertionConsumer.php`: comment at `$checkResponseSignature = false` (see Key Decisions). Check the constructor signature of `InvalidStepupCalloutResponse` before use; it is currently used with a previous exception as second argument in `handleInvalidGatewayResponse`.
- `Bindings.php`: add `createUntrustedErrorResponse` and use it at the three error exits. Sketch:
  ```php
  /**
   * The SAML2 library refuses non-success responses before verifying the signature.
   * Never pass on untrusted content: copy only the error-status fields into a new response.
   */
  private function createUntrustedErrorResponse(Response $untrusted): EngineBlock_Saml2_ResponseAnnotationDecorator
  {
      $response = new Response();
      $response->setId($untrusted->getId());
      $response->setIssueInstant($untrusted->getIssueInstant());
      $response->setIssuer($untrusted->getIssuer());
      $response->setDestination($untrusted->getDestination());
      $response->setInResponseTo($untrusted->getInResponseTo());
      $response->setStatus($untrusted->getStatus()); // Code, SubCode, Message
      return new EngineBlock_Saml2_ResponseAnnotationDecorator($response);
  }
  ```
  Check the exact SAML2 setter names and types in `vendor/simplesamlphp/saml2` while implementing. Copy only `Code`, `SubCode` and `Message` from the status array.
- `CHANGELOG.md`: add a `Security:` line under `## 7.3.1`: error responses received from IdPs and the Stepup Gateway are no longer passed on with unverified content, and the Stepup ACS now only accepts verified success responses and the two known Gateway error responses.

Anchor on method names rather than line numbers when implementing. Line numbers are fragile.

### Alternatives Considered
**Only fix `Bindings` (no Stepup guard).** Rejected: the attack would fail only because `getAssertion()` throws `RuntimeException` on an empty response. The user would get a generic error instead of the Stepup feedback page, the logs would be confusing, and a later refactor (for example `getAssertions()[0] ?? null` with a default LoA) could quietly reopen the hole.

**Only strip assertions (`setAssertions([])`) on the raw message.** Rejected in favour of a rebuilt response: it leaves the signature, extensions, encrypted assertions and other untrusted parts in place. Building a new response copies only what is needed (allowlist instead of denylist, at the data level too).

**Typed untrusted error response now.** Deferred to the optional step: cleanest contract, but it changes several type hints and is not needed to close the vulnerability.

**NoPassive denylist (previous version of this plan).** Rejected: it fixes the reported case but leaves every other status that `receiveResponse` returns normally (transparent MFA error response, future special cases) trusted by default. The allowlist closes the whole class and has the same amount of code.

**Always verify the signature first, then reject NoPassive / `!isSuccess()`.** Rejected, for these reasons:
- The SAML2 `Response\Processor::process` runs `enforcePreconditions` (status must be Success) before `verifySignature`. Non-success responses are never signature-checked. This is the root cause.
- Gateway error responses (`NoAuthnContext`, `AuthnFailed`) are unsigned by design (`$checkResponseSignature = false`). IdPs also often send unsigned error and NoPassive responses, which the regular `AssertionConsumer` accepts on purpose. Requiring a signature on every response would break the `allow_no_token`, user-cancel and IdP NoPassive flows.
- For NoPassive on the Stepup ACS the outcome is the same in both orders: rejected. The Gateway never sends NoPassive in the SFO flow. A signature check first would only change the log message.
- `checkResponseSignatureMethods` only checks the algorithm of a signature that is present. A real check would need the SAML2 `Signature\Validator` and the Gateway key setup duplicated in the Stepup ACS. That is extra code and risk for no extra protection.
- Successful responses are already signature-verified by `Processor`, and unsigned success is still rejected. So the status allowlist is the only missing control.

### Risks
- Over-strict allowlist could break the legitimate success flow: confirm that the real Gateway success response has `Code = Success`, no `SubCode`, and exactly one assertion (check `Stepup.feature` and `StepupKeyRollover.feature` mock Gateway output).
- The transparent MFA flag is only set on the `Bindings` error branch. Verify that rejecting it on the Stepup ACS does not affect the regular `AssertionConsumer` (it does not use this guard).
- The guard must throw something other than `ReceivedErrorStatusCode`. Otherwise the catch block would downgrade and continue. Confirm in tests.
- Message and status string comparisons in `handleInvalidGatewayResponse` are exact. Do not loosen them. The rebuilt response must copy `Message` unchanged so these comparisons keep working.
- The rebuilt response must keep `InResponseTo`, otherwise `getReceivedRequestFromResponse` and the transparent MFA lookup fail. It must keep `Issuer`, otherwise the feedback page's "back to SP" response loses its issuer.
- `ReceivedErrorStatusCode` responses are stored in the session as feedback info. A smaller rebuilt object is fine (and smaller), but check that it serialises the same way.
- `EngineBlock_Saml2_ResponseAnnotationDecorator` annotations (for example `getOriginalIssuer`) are not set yet at this point in `Bindings`, so a new decorator loses nothing. Verify while implementing.

# Testing

### Validation Approach
PHPUnit tests for the `Bindings` error-response rebuild and for the Stepup ACS allowlist (success path and error path), plus a Behat regression scenario. Then run the existing Stepup, NoPassive, transparent MFA and feedback features to check for regressions.

### Key Scenarios
- `Bindings::receiveResponse` with a NoPassive response that contains a (LoA3) assertion and a signature: the returned response has no assertions and no signature, and has the same status, `InResponseTo`, `Issuer` and `ID`.
- Same for a transparent MFA error response (and `isTransparentErrorResponse()` is still true) and for the response on a thrown `ReceivedErrorStatusCode`.
- The `AuthnFailedResponse` in the feedback info of a thrown `ReceivedErrorStatusCode`, after `serialize`/`unserialize` (as done when stored in the session), contains no `Assertion` (plain or encrypted) and no signature, and still has the original status, `InResponseTo` and `Issuer`.
- Unsigned NoPassive with a LoA3 assertion on the Stepup ACS: rejected with `InvalidStepupCalloutResponse`. The processing-state LoA is not updated. The SP receives no success assertion.
- Regular signed Stepup success response: still works.
- `ReceivedErrorStatusCode` with an unlisted status (for example `Responder/AuthnFailed` with a different message, `Requester/...`): rejected with `InvalidStepupCalloutResponse`.
- `NoAuthnContext` with `allow_no_token`: still LoA1. `AuthnFailed`: still the cancel page.
- IdP NoPassive on the regular ACS: still sent back to the SP as NoPassive.
- Transparent MFA error from the IdP: still passed back to the SP.
- Feedback page for an IdP error response: the "back to SP" response still contains the original status and issuer.

### Edge Cases
- Error response with an `EncryptedAssertion`: the rebuilt response contains none.
- NoPassive without an assertion on the Stepup ACS: rejected the same way.
- Unsigned plain Success: still rejected (existing behaviour).
- Transparent MFA error response (`isTransparentErrorResponse() === true`) on the Stepup ACS: rejected.
- Success with a subcode, or success with zero or more than one assertion: rejected.

### Test Changes
- **New** `tests/library/EngineBlock/Test/Corto/Module/Service/StepupAssertionConsumerTest.php`. No Stepup ACS unit test exists yet; the folder has only `AssertionConsumerTest`, `ContinueToIdpTest`, `ProcessConsentTest` and `ProvideConsentTest`. Cover the allowlist: NoPassive, transparent error, success with subcode, and unlisted `ReceivedErrorStatusCode` are rejected; the two allowed error responses and a valid success are not rejected by the guard.
- **Extend** `tests/library/EngineBlock/Test/Corto/Module/BindingsTest.php`: the three error exits return or carry a rebuilt response without assertions or signature, with the copied fields unchanged. For the `ReceivedErrorStatusCode` exit, also round-trip `getFeedbackInfo()['AuthnFailedResponse']` through `serialize`/`unserialize` and assert that the resulting XML contains no `Assertion`/`EncryptedAssertion` element.
- **Behat** in `src/OpenConext/EngineBlockFunctionalTestingBundle/Features/` (next to `Stepup.feature`, `StepupKeyRollover.feature`, `IsPassive.feature`), not `tests/e2e`: a scenario with a mock Gateway that posts an unsigned NoPassive with a LoA3 assertion.
- Nothing under `tests/` currently references NoPassive, so regression coverage for the IdP NoPassive flow depends on `IsPassive.feature`. Run it explicitly, together with the transparent MFA feature(s) and the feedback-page tests (`tests/unit/OpenConext/EngineBlockBundle/Authentication/Service/SamlResponseHelperTest.php`, `RedirectToFeedbackPageExceptionListenerTest.php`).

# Optional: Typed untrusted error response (later refactor)

> **Status: OPTIONAL.** Not needed to close the vulnerability. Do it as a separate, larger change after the quick fix is released.

### Goal
Make "verified response" and "untrusted error response" different types, so the compiler and static analysis prevent a caller from reading assertions from an error response.

### Approach (to refine when picked up)
- Add `EngineBlock_Saml2_UntrustedErrorResponse` (status, `InResponseTo`, issuer, ID, IssueInstant, Destination, transparent flag; **no** assertion accessors). `createUntrustedErrorResponse` returns it.
- Alternative with less churn: an explicit `isVerified()` flag on `EngineBlock_Saml2_ResponseAnnotationDecorator`, set only on the verified success path, and asserted in `getAssertion()`/`getAssertions()`.
- Consider replacing the normal returns for NoPassive and transparent MFA with a single result object, or a dedicated exception, so `receiveResponse()` returns only verified success responses.
- Adapt the type hints of `ProxyServer::getReceivedRequestFromResponse`, `ProxyServer::createTransparentErrorResponse`, `ProxyServer::createNoPassiveResponse`, `ReceivedErrorStatusCode::setResponse`/`getResponse` and `SamlResponseHelper::createAuthnFailedResponse`, plus their tests.
- Can be combined with the "explicit result kind" hardening mentioned in the parked `ProcessedAssertionConsumer` report.

# Parked: Issuer not pinned on the Stepup ACS

> **Status: PARKED.** This is a secondary problem, found while analysing the main Stepup ACS issue. It is not part of the delivery steps below. Pick it up after the Stepup fix is released, as its own change, with its own changelog line. It can be combined with the main fix if the change turns out to be small.

### Summary
The Stepup ACS (`/authentication/stepup/consume-assertion`, `StepupAssertionConsumer::serve`) never checks that a response was issued by the Stepup Gateway. `Bindings::receiveResponse` accepts **any known IdP** as the issuer, and it verifies the signature with **that IdP's own key** from metadata. So a success response that is correctly signed by any IdP connected to EngineBlock is accepted as a Stepup result, as long as its Audience and Destination are correct. Its `AuthnContextClassRef` (for example LoA3) is then written into the stored login and signed by EngineBlock for the SP.

**Confidence:** traced through the code (HEAD `d7c680699`) but **not yet proven** with a test.

### Why: the code path
- `StepupAssertionConsumer::serve` (~l.82-87) calls `receiveResponse($serviceEntityId, $expectedDestination)`:
  - `$serviceEntityId` is the Stepup SP entity ID (`stepupMetadataService`, or `eb.stepup.sfo.override_engine_entityid`). This is the expected **Audience**.
  - `$expectedDestination` is the Stepup ACS URL (`stepupAssertionConsumerService`).
  - No expected **issuer** is passed in, and the service checks no issuer afterwards.
- `Bindings::receiveResponse` (~l.341-355) reads the `Issuer` from the response and calls `_verifyKnownIdP`.
- `Bindings::_verifyKnownIdP` (~l.585-609) returns the Stepup Gateway entity if the issuer is the Gateway. **Otherwise it returns any IdP found in the metadata repository.** This happens on every ACS, so it doesn't depend on which endpoint received the response.
- `Response\Processor::process` (~l.410-416) gets `mapEngineBlockIdpToSaml2Idp($cortoIdpMetadata, ...)`. The signature is therefore checked against the keys of **whichever IdP the response claims as issuer**, not against the Gateway's keys.
- After that, the Stepup ACS checks (from the main plan's analysis) don't bind the issuer either:
  - `verifyReceivedLoa` compares only the received LoA with the required LoA.
  - `checkResponseSignatureMethods` checks only the signature algorithm.
  - `verifyReceivedNameID` compares the NameID with the one EngineBlock sent in the Stepup `AuthnRequest`. That NameID is visible in the user's browser.
  - `getReceivedRequestFromResponse` checks only that `InResponseTo` matches a pending request.

### Why the regular ACS has protection that the Stepup ACS lacks
On the regular ACS, the input filter `EngineBlock_Corto_Filter_Command_ValidateAuthnContextClassRef` (in `Filter/Input.php`) rejects an IdP response whose `AuthnContextClassRef` matches the blacklist pattern (the Stepup LoA identifiers). Its docblock states that it "MUST be impossible for an IdP to 'impersonate' the blacklisted values". The Stepup ACS doesn't run the input filters, so that protection is missing exactly where the LoA is decided.

### Attack scenario
Preconditions:
- an IdP connected to EngineBlock that acts maliciously: a rogue or compromised IdP, a leaked IdP signing key, or an IdP operator who is also a user
- a user of that IdP who is asked to do Stepup

1. The user logs in at the SP through the IdP. EngineBlock redirects the browser to the Gateway with a Stepup `AuthnRequest`.
2. The user (or the IdP) reads the `ID` and the `<Subject><NameID>` from that request.
3. The IdP signs a success response with its own key, with:
   - `Issuer` = the IdP's own entity ID
   - `InResponseTo` = the Stepup request `ID`
   - `Destination` = the Stepup ACS
   - Audience = EngineBlock's Stepup SP entity ID
   - Subject NameID = the NameID from the Stepup request
   - `AuthnContextClassRef` = the LoA3 identifier
4. The browser POSTs it to `/authentication/stepup/consume-assertion`. EngineBlock accepts it, records LoA3 in the stored login, and sends an EngineBlock-signed assertion with LoA3 to the SP.

### Impact
- **Second-factor bypass and LoA escalation, but only with a malicious or compromised IdP.** The SP trusts LoA values that EngineBlock guarantees come from the Stepup Gateway. In practice any connected IdP can assert them.
- This breaks the trust model that `ValidateAuthnContextClassRef` is meant to enforce: IdPs must never be able to assert Stepup LoA values.
- The likelihood is lower than the main issue. A normal user can't do this alone; they need control over an IdP or its key. So the severity is lower, but the integrity impact for SPs that rely on LoA is the same.

### Related observation
The reverse also holds: `_verifyKnownIdP` accepts the Stepup Gateway as issuer on the **regular** ACS. A Gateway-signed response would need EngineBlock's regular SP Audience, which the Gateway never issues, so this is probably not exploitable. Check it while fixing.

### Proposed fix (to refine when picked up)
- **Key decision:** the Stepup ACS accepts only responses whose `Issuer` equals the configured Stepup Gateway entity ID (`stepupIdentityProvider->entityId`). This applies to the success path **and** the error path (`AuthnFailed`, `NoAuthnContext`).
- Preferred: enforce the issuer **before** signature verification, so the Gateway's keys are always the ones used. For example, give `receiveResponse` an optional `$expectedIssuer` parameter, or add a dedicated `receiveStepupResponse()` that fails if the issuer is not the Gateway. Then a response "from" another IdP is never verified with that IdP's key.
- Minimum: check `getIssuer()->getValue()` against the Gateway entity ID in `StepupAssertionConsumer::serve`, directly after `receiveResponse` and in the `ReceivedErrorStatusCode` catch. Throw `InvalidStepupCalloutResponse` otherwise. This fits next to the allowlist guard from the main plan.
- Optional: on the regular ACS, reject the Stepup Gateway as issuer.
- `CHANGELOG.md`: its own `Security:` line (or shared with the main fix if combined).

### Testing (when picked up)
- PHPUnit (`StepupAssertionConsumerTest`): a correctly signed success response from a regular IdP with LoA3 is rejected, and the processing-state LoA is not updated. The same applies to an error response with a non-Gateway issuer. The Gateway issuer still works.
- Behat in `src/OpenConext/EngineBlockFunctionalTestingBundle/Features/`: a mock IdP posts a self-signed LoA3 response to the Stepup ACS and gets rejected.
- Regression: `Stepup.feature` and `StepupKeyRollover.feature`. The key rollover changes the Audience (the entity ID override), not the Gateway issuer, but confirm that.

### Risks
- Environments where the Gateway entity ID in the metadata or configuration differs from the `Issuer` the Gateway actually sends. Check the configuration (`stepupIdentityProvider` in the DI container) and the mock Gateway in the functional tests.
- If issuer pinning is moved into `Bindings`, keep the regular ACS behaviour unchanged (any known IdP).

# Parked: ProcessedAssertionConsumer

> **Status: PARKED.** This is a separate report and plan. It is not part of the Stepup ACS delivery steps below. Pick it up after the Stepup fix is released, as its own change, with its own changelog line and its own branch.

### Summary
`/authentication/proxy/processed-assertion` (`ProxyController::processedAssertionAction`, `GET`+`POST`) is a public route. The service behind it, `EngineBlock_Corto_Module_Service_ProcessedAssertionConsumer::serve`, is meant to receive only EngineBlock's own parked response from the internal binding. If nothing is parked, `Bindings::receiveResponse` falls back to reading the HTTP binding and runs the full IdP verification. The service then sends the response to the SP **without any further checks**. An authenticated user can probably replay their own IdP-signed response directly to this endpoint and skip the whole EngineBlock processing chain: Stepup/LoA, PDP, SRAM, ARP, attribute manipulation and consent.

**Confidence:** traced through the code but **not yet proven** with a test. Step 1 of this plan is to prove or disprove it.

### Context: what `receiveResponse()` can return
`EngineBlock_Corto_Module_Bindings::receiveResponse($serviceEntityId, $expectedDestination)` has five outcomes:
1. **Internal-binding message** (l.~316): a response that EngineBlock built and parked itself through `sendInternal` / `_internalBindingMessages[KEY_RESPONSE]`. It is returned **without any verification** ("we trust our own responses").
2. **Verified success:** `Response\Processor::process` has checked the signature, the timings and the Destination.
3. **NoPassive:** the raw, unverified response, which may still contain an assertion.
4. **Transparent MFA error:** the raw, unverified response, with `setIsTransparentErrorResponse(true)`.
5. **Exception:** `ReceivedErrorStatusCode` or a verification, signature or clock exception.

In addition, `_verifyKnownIdP` accepts any known IdP as the issuer (and the Stepup Gateway on any ACS). It does not tie the issuer to the IdP the user was sent to.

### Callers of `receiveResponse()`
| Caller | Reachable via | Success | NoPassive | Transparent MFA | Exception |
|---|---|---|---|---|---|
| `AssertionConsumer` | HTTP | OK | OK (new response via `createNoPassiveResponse`) | OK (`createTransparentErrorResponse`) | OK |
| `StepupAssertionConsumer` | HTTP | issuer not pinned (see **Parked: Issuer not pinned on the Stepup ACS**) | **bug** (main plan) | **bug** (main plan) | OK |
| `ProvideConsent` | internal only (no Symfony route) | OK | n/a | n/a | n/a |
| `ProcessedAssertionConsumer` | internal **and public HTTP** | **this report** | not checked, but safe in the end | not checked, but safe in the end | OK |

### Current implementation (`ProcessedAssertionConsumer::serve`)
- It calls `receiveResponse(getUrl('spMetadataService'), getUrl('assertionConsumerService'))`. These are the **same Audience and Destination as the regular ACS**, so any IdP response meant for EngineBlock passes verification here.
- Then `getReceivedRequestFromResponse` → `clearStepByRequestId` → `unsetProcessingMode` → `createEnhancedResponse` → `sendResponseToRequestIssuer` → `clearFlowContext`.
- There is **no** check that the response came from the internal binding, **no** status check, **no** issuer check and **no** check that the processing chain was completed.
- In the normal flow, `ProxyServer` (l.~735) parks the enhanced response with `setDeliverByBinding('INTERNAL')` and sets `setReturn(getUrl('processedAssertionConsumerService'))`. After that, `ProvideConsent` / `ProcessConsent` reach this service in-process.

### Suspected attack path
1. The user starts a login at an SP through EngineBlock.
2. The IdP posts its signed response to the regular ACS. `AssertionConsumer` runs the input filters, which store `$_SESSION['<sp>><reqId>']['collabPersonId']` and the processing state, and then redirects to Stepup, SRAM or consent.
3. Instead of continuing, the user POSTs the **same IdP-signed response** (which they saw in their own browser) to `/authentication/proxy/processed-assertion`.
4. Nothing blocks it:
   - Nothing is parked, so `receiveResponse` verifies the HTTP message, and that verification passes.
   - The InResponseTo maps to the request in the session.
   - `clearStepByRequestId` passes because the step exists.
   - Processing mode is only an in-memory flag.
   - The output filter finds the collabPersonId in the session.
   - The SAML2 library has no replay protection.
5. Result: EngineBlock signs the response and sends it to the SP. Skipped along the way: Stepup/LoA enforcement, PDP (`EnforcePolicy`), SRAM, ARP, IdP attribute manipulation, `FilterReservedMemberOfValues` and consent. The SP gets the IdP's own attributes and AuthnContextClassRef. With `eb.run_all_manipulations_prior_to_consent` enabled, the output commands are skipped as well, so the raw IdP NameID can leak too.
6. This needs only a normal authenticated user, not a malicious IdP.

If NoPassive or a transparent MFA error is posted here instead, the outcome is safe: `sendResponseToRequestIssuer` strips the assertions for a non-Success status, and `createEnhancedResponse` crashes earlier when there is no assertion.

### Proposed fix (to refine when picked up)
- **Key decision:** `ProcessedAssertionConsumer` accepts **only** the internal binding.
- Add `Bindings::receiveInternalResponse()`, which returns the parked `KEY_RESPONSE` message or throws `EngineBlock_Corto_Module_Bindings_Exception` when nothing is parked. Use it in `ProcessedAssertionConsumer::serve` instead of `receiveResponse`.
- Alternative or extra: remove the public Symfony route (`authentication_proxy_processed_assertion`), or restrict it to rejecting every request, if nothing external relies on it. `getUrl('processedAssertionConsumerService')` is still used as the internal `Return` value, so check that URL generation keeps working.
- Optional hardening: give `receiveResponse` an explicit result kind (verified success / unverified error / internal), so no caller can confuse these cases again.
- `CHANGELOG.md`: its own `Security:` line.

### Testing (when picked up)
- **Step 1, proof:** a Behat scenario in `src/OpenConext/EngineBlockFunctionalTestingBundle/Features/`. Log in to an SP that requires Stepup (or consent). After the IdP response, POST the same response to `/authentication/proxy/processed-assertion`. Today this is expected to give the SP an assertion. After the fix it must be rejected.
- A PHPUnit test for `ProcessedAssertionConsumer`: no parked message → exception. Parked message → unchanged behaviour.
- Regression runs: the consent, Stepup, SRAM and PDP features, because they all end in this service through the internal binding.

### Risks
- Some flows may reach this service over HTTP on purpose (for example a GET after a redirect). Search the codebase and the Behat features for redirects to `processedAssertionConsumerService` before removing HTTP support.
- Internal binding messages live in memory per request. Make sure every legitimate path parks and consumes the message in the same PHP request.

# Delivery Steps

### * Step 1: Rebuild error responses in Bindings without untrusted content
`Bindings::receiveResponse` never returns or throws an error response that contains assertions, a signature or other untrusted parts.

- Add private helper `createUntrustedErrorResponse` to `EngineBlock_Corto_Module_Bindings`. It builds a new `SAML2\Response` and copies only `Status` (`Code`, `SubCode`, `Message`), `InResponseTo`, `Issuer`, `ID`, `IssueInstant` and `Destination`, with a comment explaining why.
- Use it in the NoPassive return, in the transparent MFA return (still setting `setIsTransparentErrorResponse(true)`), and in `ReceivedErrorStatusCode::setResponse(...)`.
- Keep the return type `EngineBlock_Saml2_ResponseAnnotationDecorator`, so no callers change.
- Extend `tests/library/EngineBlock/Test/Corto/Module/BindingsTest.php` for the three exits, including a `serialize`/`unserialize` round-trip of the `AuthnFailedResponse` feedback info (no `Assertion` after the round-trip).

###   Step 2: Add an allowlist guard for returned responses in the Stepup ACS
The Stepup ACS only continues with a plain verified `Success` response; everything else that `receiveResponse` returns normally is rejected.

- Add private method `assertVerifiedSuccessResponse` to `StepupAssertionConsumer`. It requires `Code === Constants::STATUS_SUCCESS`, no `SubCode`, `!isTransparentErrorResponse()` and exactly one assertion.
- Call it in `serve` directly after `receiveResponse`, before `getReceivedRequestFromResponse`, `verifyReceivedLoa` and `updateProcessingStateLoa`.
- On failure, log a warning with status and InResponseTo and throw `EngineBlock_Corto_Exception_InvalidStepupCalloutResponse` (not a `ReceivedErrorStatusCode`, so the downgrade `catch` is bypassed).
- Add the `Security:` line under `## 7.3.1` in `CHANGELOG.md`.

###   Step 3: Document and pin the Gateway error-path allowlist
The only error responses that continue are `Responder/AuthnFailed` (cancel) and `Responder/NoAuthnContext`; all others are rejected.

- Add a comment at `$checkResponseSignature = false` in `serve` explaining that Gateway error responses are unsigned, never read an assertion, and can only downgrade to LoA1 with `allow_no_token`.
- Keep `handleInvalidGatewayResponse` logic unchanged; add a short docblock stating it is the allowlist for error responses.
- No change to the regular `AssertionConsumer`.

###   Step 4: Add regression tests and run the relevant suites
Tests cover the attack, the allowlist boundaries and the existing good flows.

- Create `tests/library/EngineBlock/Test/Corto/Module/Service/StepupAssertionConsumerTest.php` covering the allowlist (rejected: NoPassive with LoA3 assertion and LoA not updated, transparent error, success with subcode, unlisted error status; accepted: valid success, cancel, NoAuthnContext).
- Add a Behat scenario in `src/OpenConext/EngineBlockFunctionalTestingBundle/Features/` (next to `Stepup.feature`), using a mock Gateway that posts an unsigned NoPassive.
- Run the PHPUnit suites for `Corto/Module`, `SamlResponseHelperTest` and `RedirectToFeedbackPageExceptionListenerTest`, and the Behat features `Stepup.feature`, `StepupKeyRollover.feature`, `IsPassive.feature` and the transparent MFA feature(s), to rule out regressions.

###   Step 5 (optional, later): Introduce a typed untrusted error response
Separate, larger refactor after the quick fix is released; see **Optional: Typed untrusted error response**.

- Add `EngineBlock_Saml2_UntrustedErrorResponse` (or an `isVerified()` flag on the decorator) and return it from `createUntrustedErrorResponse`.
- Adapt the type hints in `ProxyServer`, `ReceivedErrorStatusCode` and `SamlResponseHelper`, and their tests.
- Re-run the full PHPUnit and Behat suites.