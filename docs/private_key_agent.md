# Private Key Agent

EngineBlock can delegate signing and assertion decryption to a [Private Key Agent](https://github.com/OpenConext/OpenConext-private-key-agent) instead of reading local private key files. Using a Private Key Agent is optional; by default keys use local files (`backend: local`), and local and agent keys can be mixed in the same configuration.

## Configuration

Configure keys under `encryption_keys` and the agent endpoint under `private_key_agent` in `parameters.yaml`. Do not configure `surfnet_saml.hosted` or `surfnet_saml.private_key_agent` directly; EngineBlock wires the SAML bundle from `encryption_keys` and `private_key_agent`.

```yaml
parameters:
    encryption_keys:
        default:
            backend: agent
            publicFile: /config/engine/engineblock.crt
            agent:
                key: engineblock-default        # key name in the agent, [a-zA-Z0-9_-]{1,64}
                token: '%env(trim:file:PKA_DEFAULT_TOKEN_FILE)%'
                operations: [sign, decrypt]
        rollover:
            backend: agent
            publicFile: /config/engine/rollover.crt
            agent:
                key: engineblock-rollover
                token: '%env(trim:file:PKA_ROLLOVER_TOKEN_FILE)%'
                operations: [sign]

    private_key_agent:
        base_url: 'https://pka.example.org'     # http:// is only allowed for loopback with allow_insecure_http: true
        allow_insecure_http: false
        timeout: 3.0                            # idle timeout in seconds (0.1-30)
        max_duration: 5.0                       # total time per request in seconds (0.1-60)
```

### Rules

- Every key in `encryption_keys` needs `publicFile`. An agent key (`backend: agent`) must not set `privateFile`, and unknown fields are rejected at container build time.
- Every agent key needs the `sign` operation.
- Only the `default` key may include `decrypt`, because EngineBlock only decrypts received assertions with `default`.
- Keep bearer tokens out of `parameters.yaml` (for example via `%env(trim:file:...)%`).
- `private_key_agent` is ignored when no key uses `backend: agent`.

## Deployment and validation

- Container cache warmup requires neither private keys, certificates, nor bearer tokens. Tokens are resolved only when an agent operation runs.
- Rebuild the container cache after changing a key's `backend`.
- Once certificates are mounted, run the following command to check certificate files, fingerprint uniqueness, and key mappings. Bearer tokens and agent connectivity are checked only when an agent operation runs.

  ```bash
  bin/console surfnet:saml:validate-private-key-agent
  ```

## Runtime behaviour

- Each signature or decryption performs a single request to the Private Key Agent.
- There are **no retries** and **no fallback** to a local private key.
- An agent failure fails the login or metadata request with the generic error page.

## Encrypted assertions (RSA-OAEP requirements)

When the `default` key uses the Private Key Agent, encrypted assertions received from IdPs must use either:

- `http://www.w3.org/2001/04/xmlenc#rsa-oaep-mgf1p`, or
- `http://www.w3.org/2009/xmlenc11#rsa-oaep` with explicit `DigestMethod` and `MGF` parameters.

Parameterless `xmlenc11#rsa-oaep` is rejected before the agent is called. A local `default` key (`backend: local`) still decrypts parameterless `xmlenc11#rsa-oaep`.

Before switching the default key to the agent, search for `Received encrypted Assertion` log entries with
`incomplete_xmlenc11_oaep` set to true, or whose `key_transport_algorithms` contain an algorithm other than the two
listed above (such as `xmlenc#rsa-1_5`). The `issuer` field identifies the IdP to contact.

## Key rollover

- Signing and metadata rollover work the same way as with local keys: add a new key ID under `encryption_keys` and update remote entities to use its metadata/SSO route.
- Replacing the `default` key is a coordinated change of the decryption identity: EngineBlock never decrypts assertions with any key ID other than `default`. See also [Metadata generation](metadata_generation.md).
