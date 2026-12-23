# Release signing process

phpdup's self-update verifies release artifacts against a **signed release
manifest** before installation. This document describes the integrity model
introduced by the once-S05 rebuild (php-dup-finder-once-005): every check
**fails closed** — a placeholder key, a missing manifest, or a tampered
artifact aborts the install with an explicit error instead of passing.

The signing scheme described here is the **interim symmetric (HMAC) one**;
the end design is the asymmetric ed25519 wire-up recorded in "Signing
roadmap". No step in this document ever puts the signing secret into
shipped bytes — doing so was the flaw php-dup-finder-once-027 names.

## Overview

Each GitHub release published by the workflow attaches six files:

| File | Purpose |
|------|---------|
| `phpdup.phar` | The self-contained PHAR binary |
| `phpdup.release.json` | **Signed release manifest**: tag-bound JSON pinning the artifact's SHA-256 |
| `phpdup.release.json.sig` | HMAC-SHA256 (hex) over the **manifest bytes** |
| `phpdup.phar.sha256` | Checksum sidecar for manual installs, in GNU coreutils `sha256sum --check` format — exactly `<hash>  phpdup.phar` (TWO spaces; text mode), so `sha256sum --check phpdup.phar.sha256` works verbatim from a directory holding both files. **Not trusted by `self:update`** (see below) |
| `phpdup.build.json` | Reproducible-build metadata (once-S11): resolved `sugarcraft/*` `dev-master#<sha>` refs, composer content-hash, PHP runtime, build instant — audit attribution only: the stamps ride beside the artifact and inside its `dist-info.json`, and the phar itself is **not byte-reproducible** (E-46 / once-111) |
| `phpdup.releasenotes.md` | Human-readable summary the `publish` job attaches as the GitHub release **body** |

The manifest shape (schema 1):

```json
{
    "schema": 1,
    "tag": "v1.2.3",
    "file": "phpdup.phar",
    "sha256": "<64-hex sha256 of phpdup.phar>"
}
```

## Current publication status (re-verified against api.github.com 2026-12-23)

Every fact below was re-checked against the live API at the date in the
heading; the commands that establish them are pinned at the end of this
section ("Re-check recipe") so any future reader can re-derive the same
answer instead of trusting this prose.

- **No tag has been published through this workflow chain yet.** The only
  release, `v1.0.0` (published 2026-05-11), predates the once-S05 signing
  rebuild and its assets are hand-attached: releases here are mutable and
  assets individually hand-swappable — the once-188 census comment in
  `.github/workflows/release.yml` names the practice outright ("they have
  been"). As of the 2026-12-23 re-check the release carries **two** assets,
  `phpdup.phar` and `phpdup.phar.sha256` — not the designed six: the
  signed-manifest pair (`phpdup.release.json` + `phpdup.release.json.sig`),
  `phpdup.build.json` and `phpdup.releasenotes.md` are absent. The README's
  `releases/latest/download/phpdup.phar` (and `.sha256`) URLs therefore
  resolve today (HTTP 200 verified 2026-12-23; the live sidecar pins the
  artifact at `7d70ea6f13227d60f59b82b0ecbdfd85a459f89ca1600f53d711cf0df0fa237c`
  — the once-S189 re-shipped build), while the manifest URLs still answer
  HTTP 404. The downloadable phar is an **unsigned** artifact: the plain
  `phpdup.phar.sha256` sidecar is a manual-install convenience and, as the
  table above says, is **not trusted by `self:update`**. The six-asset shape
  starts working with the first `v*` tag pushed once the `HMAC_SECRET_KEY`
  secret is configured (the sign step refuses to run without it, so no
  gate-clean release — and no complete asset set — exists until then).
  **End-to-end run status, re-verified against the repository's Actions
  secrets list 2026-12-23: `HMAC_SECRET_KEY` is still not configured** — the
  first real run therefore stops at the sign step with its designed
  refusal, and that stop is the disclosed blocker the once-S126 gate
  accepts, not a workflow defect. The gate needs no key in the tree: the
  real secret reaches it only through the `PHPDUP_UPDATE_VERIFICATION_KEY`
  job env (below). A published phar then installs fine, but later live
  `self:update` runs refuse on the compiled placeholder key **by design** —
  under the interim symmetric scheme there is no key-safe way to lift that
  refusal, and hand-editing the secret into the constant is the withdrawn
  path (php-dup-finder-once-027). The ed25519 wire-up in "Signing roadmap"
  is what makes live updates verify safely.
- **`phpdup self:update` against today's live `v1.0.0` refuses before
  transferring anything**, and it names the real gap: the phar asset is
  present, so the client reports the missing signed pair — "Release
  carries no signed manifest (phpdup.release.json +
  phpdup.release.json.sig). Refusing to install unverifiable bytes." — and
  exits 1. Against a release with no `phpdup.phar` at all it instead names
  the missing phar asset and exits 1 the same way. Both refusals are honest
  client behavior, pinned in `tests/Unit/Cli/UpdateCommandTest.php`.
- **The six-asset rule above is CI-enforced, not aspirational, as of
  E-94 (once-188):** the release workflow's post-publish leg
  "Asset census — the release carries exactly the six staged assets"
  fetches the release **object** from the API and fails the run when any of
  the six staged files is missing, or when the release carries an asset the
  workflow never staged. Today's two-asset `v1.0.0` predates that leg and
  sits outside the chain — the census binds every future `v*` publish; it
  does not retroactively flag historical tags. Closing the gap on the
  signed legs means publishing the next release through the full chain,
  not hand-attaching the remaining four files.
- **`composer require --dev detain/php-dup-finder` does not resolve** from a
  fresh stable project: the package's `sugarcraft/*` dependencies are
  pinned to `dev-master#<sha>` (once-S11), and pinned dev-version VCS
  requirements are not resolvable transitively. Install from source until
  upstream tags land (README "Composer — not yet a one-line route"; the
  measured pin count lives in that README section, not here, and the belt
  `tests/Unit/Build/PinCensusBeltTest.php` derives the census from
  `composer.json` and asserts both agree (E-80) — counts re-stale, the
  mechanism does not).

### Re-check recipe (run it; paste the echo into the commit that re-dates this section)

```bash
# 1. What does the release object hold? (establishes the asset bullets above)
timeout 60 gh release view --repo detain/php-dup-finder \
  --json tagName,name,publishedAt,assets \
  --jq '{tagName, name, publishedAt, assets: [.assets[].name]}'
# 2026-12-23T08:19Z answer:
# {"assets":["phpdup.phar","phpdup.phar.sha256"],"name":"v1.0.0","publishedAt":"2026-05-11T05:51:43Z","tagName":"v1.0.0"}

# 2. Is the signing secret configured yet? (establishes the run-status bullet)
timeout 60 gh secret list --repo detain/php-dup-finder
# 2026-12-23T08:19Z answer: four CODACY/CODECOV/SCRUTINIZER rows, no
# HMAC_SECRET_KEY.

# 3. Do the download URLs answer? (establishes the 200/404 claims)
for u in phpdup.phar phpdup.phar.sha256 phpdup.release.json; do
  timeout 30 curl -sIL -o /dev/null \
    -w "%{http_code} .../releases/latest/download/$u\n" \
    "https://github.com/detain/php-dup-finder/releases/latest/download/$u"
done
# 2026-12-23T08:19Z answer: 200 / 200 / 404.
```

A six-asset answer on step 1 for a `v*` tag means the workflow chain
published it and the once-188 census held; any other shape means the
prose above needs re-dating from a fresh echo, not editing from memory.

## How it works

1. **Signing** (release workflow, `build-and-sign` job):
   - On a `v*` tag push, GitHub Actions builds the PHAR and writes
     `phpdup.phar.sha256` in the exact `sha256sum --check` format above.
   - Builds `phpdup.release.json` embedding the tag, artifact name, and the
     hash **re-parsed from that same sidecar file** — a sidecar line that
     deviates from the format aborts the job rather than pinning garbage.
   - Computes `HMAC-SHA256(phpdup.release.json, HMAC_SECRET_KEY)` **with the raw
     secret string** — no base64 transform on either side — and writes
     `phpdup.release.json.sig`.
   - The `HMAC_SECRET_KEY` secret is attached **only to the sign step** (and the
     verify gate), never to the upload step. The sign step refuses to run when
     the secret is unset or empty — no silent empty-key signatures.

2. **Round-trip gate** (two sequential jobs — `roundtrip-verify` then
   `placeholder-refusal`; together they block publishing. once-S126 /
   php-dup-finder-once-028 split the old single mixed job into checks whose
   expectations are each always satisfiable, in sequence):
   - `roundtrip-verify` — the **real-key flow**, through the actual
     `UpdateCommand` code path (offline mode below): good artifact → exit 0;
     tampered copy → exit 1. The signing secret reaches this job **only**
     via the `PHPDUP_UPDATE_VERIFICATION_KEY` job env (REL-06's lever —
     see "Setting up HMAC_SECRET_KEY"), so the gate proves sign↔verify
     agreement with the real secret **without** the secret ever being
     compiled into shipped bytes.
   - `placeholder-refusal` — the **keyless leg**, run against the source
     constant with the key **absent at every level of the job** (no job
     env, no step env, no secret reference anywhere in it): the compiled
     placeholder must refuse → exit 1. Keylessness is now auditable as a
     property of job scoping rather than step ordering, which is what makes
     the refusal leg and the real-key leg satisfiable together at last:
     under the withdrawn pre-once-S125 docs (real key compiled into the
     constant) this leg could never pass alongside a working flow.
   The `publish` job needs the chain's end job, so it runs only when all
   three legs hold, in sequence.

3. **Verification** (`phpdup self:update`):
   - Fetches the release metadata, then downloads `phpdup.phar`,
     `phpdup.release.json` and `phpdup.release.json.sig`.
   - Verifies the HMAC over the manifest bytes against the pinned verification
     key. A placeholder or empty key **refuses** (explicit error, exit 1).
   - Validates the manifest: supported `schema`, `file == "phpdup.phar"`, and
     `tag` equal to the tag in the release metadata response (replay binding).
   - Hashes the downloaded artifact and requires equality with the sha256
     pinned **inside the verified manifest**. The plain `phpdup.phar.sha256`
     sidecar is deliberately ignored: a checksum arriving in the same response
     as the artifact it describes provides no protection — that was the old
     fail-open fallback and it is gone.
   - Only then replaces the running phar atomically.

`--allow-unsigned` no longer exists. The only unchecked path is
**`--dev-allow-unsigned`**, confined to development rigs: it skips the manifest
legs entirely and prints a loud banner on both the output and **stderr**. Never
use it for a production install. The flag does not bypass the scheme law: beside
the once-S44 trust door (release assets must be https on exactly
`api.github.com` or `objects.githubusercontent.com`), the download venue itself
refuses any URL that is not literally lowercase `https://` — a `file://` read, a
`php://` stream, or plain `http://` is refused out loud, naming the scheme,
before anything is opened or written (php-dup-finder-shell-040).

## Offline verification mode

The same code path can verify already-downloaded files without network and
without running from a phar — this is what the CI round-trip gate drives, and
it is also useful for manual audits:

```bash
php bin/phpdup self:update \
  --verify-artifact=phpdup.phar \
  --verify-manifest=phpdup.release.json \
  --verify-signature=phpdup.release.json.sig
# exit 0 = verified; exit 1 = tampered / malformed / placeholder key
```

Offline mode skips the tag-vs-release-metadata binding (there is no live
release to bind against); the signature, schema, artifact-name and sha256
checks all run.

## Transport and install-check truth (once-S91)

`self:update` reads the release API and writes binaries, so a lie can enter in
two places: the **reply** and the **swap**. Both are pinned at the transport
level — `tests/Unit/Cli/UpdateCommandTest.php` drives the real code against a
forked loopback HTTP server on an ephemeral port (hermetic, no network group,
no external dial).

- **The HTTP status is part of the reply.** A body is decoded as release data
  only for an HTTP 2xx. GitHub answers rate limits (403), bad credentials
  (401), an unpublished repository (404) and its own outages (5xx) with JSON
  *error* bodies; those used to flow into the release logic and surface as a
  misleading `Asset phpdup.phar not found in release unknown`. Each status now
  refuses with its own honest message. A `Retry-After` header (either form) is
  reported back as guidance — the command is one-shot and never re-dials on
  its own — and a 2xx reply with no usable JSON body (e.g. 204) says exactly
  that instead of blaming the network.
- **The metadata request does not follow redirects.** It is the one request
  that can carry `Authorization`, and a credential must never be replayed onto
  a host the caller did not choose; a 3xx surfaces as a refusal. Asset
  downloads *do* follow redirects (GitHub serves them through a CDN hop) and
  carry no credentials at all — see the token note below.
- **A download counts as complete only when the received bytes agree with the
  declared `Content-Length`,** and a `206` / `Content-Range` reply is refused
  outright: this client never sends a `Range` request, so a range reply
  describes a slice, not the artifact, and a length that matches the *range*
  is a lie the old leg would have accepted as a finished download.
- **The previous phar is kept until the new one proves itself.** The swap
  renames the running phar to a `.backup.*` sibling, renames the downloaded
  artifact into place, then runs a post-install check **at the final path** —
  present, readable, non-empty, and on a verified install still hashing to the
  signed manifest's pin. Only then is the backup deleted. If the check fails,
  the backup is restored automatically and exit 1 carries the reason; if the
  restore itself fails, the manual recovery command is printed. The older
  order deleted the good binary on the strength of a rename alone, so
  "rollback is automatic" was true for only half the failure shapes
  (php-dup-finder-once-114). On a `--dev-allow-unsigned` install there is no
  signed pin to re-check, so the post-install check is deliberately weaker
  (readable and non-empty) — as loud as the mode that allows it.

### Tokens and private repositories (once-S91: documented, deliberately absent)

- `GITHUB_TOKEN` (environment only — never a CLI option) is sent as a bearer
  token on the `api.github.com` metadata request, and is the one request the
  client refuses to redirect. Refusals name the variable, never its contents;
  no output path prints a token value.
- **Release asset downloads carry no authentication, so `self:update` does not
  support private releases.** That is documented-absent behavior, not an
  oversight: asset URLs redirect to a CDN host this client will not hand a
  credential to, and there is no `--token` flag to imply otherwise. For a
  private release, download with an authenticated client (`gh release
  download`) and check the bytes locally with the offline `--verify-*` mode
  above.

## Setting up HMAC_SECRET_KEY

> **Status (interim symmetric scheme):** the `VERIFICATION_KEY` constant in
> `src/Cli/UpdateCommand.php` ships the build placeholder in the tracked
> tree, so every live verification **refuses by design** — and that is the
> honest posture, not a gap to close by hand. An earlier revision of this
> document instructed the release manager to write the real secret into
> that constant; that instruction is **withdrawn** (php-dup-finder-once-027
> / REL-01): `build-phar.php` packs `src/` with plain uncompressed
> `addFile` calls and the release build runs the builder without any
> `--compress` flag, so a compiled secret is strings-extractable from every
> shipped phar and turns every installer into an authority that can mint
> valid manifests. The safe path to live verification is the asymmetric
> migration in "Signing roadmap"; until it lands, configure the secret
> **workflow-side only**.

1. Go to **Settings → Secrets and variables → Actions** in the repository.
2. Add repository secret `HMAC_SECRET_KEY`. Value: a long random string
   (e.g. `openssl rand -hex 32`). The workflow consumes it **raw, with no
   encoding either side**, and only in two places: the sign step, and the
   job env of the `roundtrip-verify` gate job (its two key-carrying legs);
   the successor `placeholder-refusal` job deliberately carries no key at
   any level.
3. Leave `VERIFICATION_KEY` at its placeholder. The placeholder string
   itself (`REPLACE_WITH_REAL_PUBLIC_KEY`) names the end state: under the
   ed25519 roadmap the constant is replaced by a **public** key —
   something that is safe to ship — never by the signing secret.
4. Tag a release; the round-trip gate proves sign↔verify agreement with the
   real key (supplied through `PHPDUP_UPDATE_VERIFICATION_KEY`, never
   compiled in) **before** `publish` can attach any assets. Live
   `self:update` keeps its designed refusal until the roadmap lands; a
   dev/CI rig may opt into verification with the environment override
   below.

For dev/CI experiments the verification key can also be supplied without a
rebuild via the environment override `PHPDUP_UPDATE_VERIFICATION_KEY`
(raw string, same form as the secret) — under the interim scheme this is
the *only* sanctioned way to run verification with a real key, and it is
what the release workflow's `roundtrip-verify` job runs on.

**Precedence:** a non-empty `PHPDUP_UPDATE_VERIFICATION_KEY` **overrides the
compiled `VERIFICATION_KEY` constant**; with no override set, the compiled
constant is used. When the override differs from the compiled key, every
`self:update` run prints a loud banner first (in-band and mirrored raw to
stderr) naming the env var, so a masked compiled key can never verify
silently and CI/dev verdicts stay explainable.

## Making a signed release

```bash
# 1. Ensure HMAC_SECRET_KEY is configured as a repository secret; the
#    VERIFICATION_KEY constant stays at its placeholder (see "Setting up
#    HMAC_SECRET_KEY" — the secret never enters the tree)
# 2. Move the version identity with the release: `Util/Version.php::STRING`
#    must equal the tag's version core — the version-parity job in
#    .github/workflows/ci.yml fails the build when the two diverge
# 3. Tag and push the release
git tag v1.2.3
git push origin v1.2.3
# GitHub Actions will then:
#   - build the PHAR + sha256sum-format checksum sidecar + signed manifest (secret on the SIGN step)
#   - run the round-trip gate as two sequential jobs: the real-key flow (good verifies /
#     tampered refuses; key via the PHPDUP_UPDATE_VERIFICATION_KEY job env, never in bytes),
#     then the keyless placeholder-refusal job (no key anywhere — the shipped posture must refuse)
#   - publish the GitHub release with all six assets only if the whole chain passed
```

## Key rotation

1. Generate a new random secret (e.g. `openssl rand -hex 32`).
2. Replace the `HMAC_SECRET_KEY` repository secret. Nothing in the tracked
   tree changes — `VERIFICATION_KEY` holds the placeholder before and after
   the rotation, because the secret is workflow-side only (see "Setting up
   HMAC_SECRET_KEY").
3. Tag and push the new release; the round-trip gate blocks publication if
   the sign and verify legs drift apart (both read the same repository
   secret, so a drift means the swap was half-applied).
4. Interim-scheme caveats: a manifest signed with the old key can never
   verify against the new one, and installed clients hold no key to
   rotate — they hold the placeholder.
   What must be re-pointed out-of-band: any rig that pinned a real key via
   `PHPDUP_UPDATE_VERIFICATION_KEY` (set it to the new secret), and any
   phar produced under the old withdrawn in-source instruction (upgrade or
   replace it; it still embeds the retired key). Once the "Signing roadmap"
   lands, private-key rotation becomes a signing-side custody swap whose
   client-visible half is a public-key release — its exact key-transition
   design belongs to that step.

## Signing roadmap — the ed25519 wire-up (the final design)

The symmetric scheme documented above is **interim transport protection,
not the end state**. Treating it as final is what forced this document's
withdrawn "write the secret into the constant" instruction: no key-safe
symmetric configuration lets a shipped client verify, because the client
would carry the very secret that mints valid manifests. The ed25519
wire-up is recorded here as the follow-up — **its own step when funded** —
and no workflow or client change is authorised by this document alone.

- Generate an ed25519 keypair in a minisign-shaped envelope. The **public**
  half compiles into the client (the placeholder constant literally reads
  `REPLACE_WITH_REAL_PUBLIC_KEY`); the **private** half exists only as the
  signing job's secret, held in owner-side custody outside the repository
  and outside every artifact.
- The sign step emits `ed25519-sign(manifest bytes, PRIVATE_KEY)`; the
  client verifies with the embedded public half. A shipped phar then
  carries nothing that could mint a signature — reading every byte of an
  installation confers no signing authority — which closes exactly the gap
  once-027's raisers (REL-01 / SUPPLY-02) describe.
- The fail-closed arms (placeholder refusal, tamper refusal, round-trip
  gate) carry over unchanged. Signature/manifest schema changes travel with
  that step per the project's schema-bump law — not with this document.
- Until it lands: treat `self:update` integrity as **transport protection,
  not publisher authentication**. For a fresh install, download over the
  browser and compare the sha256 against a value obtained through a second
  channel; for a live update, the designed placeholder refusal stands.

## Security notes — honest limits of the current scheme

- **HMAC is symmetric, and that is structural.** The verification key *is*
  the signing secret: any configuration in which live verification
  succeeds under this scheme necessarily places the secret in the shipped
  bytes (uncompressed `src/` in the phar — strings-extractable), which is
  precisely why the in-source setup step was withdrawn and why the
  constant deliberately keeps shipping the placeholder. The check defends
  against network/release-storage attackers and torn or replaced downloads
  — today, whenever a real key is supplied per-rig through
  `PHPDUP_UPDATE_VERIFICATION_KEY` — but **anyone who holds the key can
  mint signatures that pass** ("symmetric-secret forging", the finding's
  name). That flaw is unfixable inside a symmetric scheme; "Signing
  roadmap" is the fix, not a note beside it.
- The placeholder now **fails closed**: before this rebuild a placeholder key
  plus an unset signing secret combined into releases that "verified" against
  nobody. Now a release whose signature does not verify against a real key
  cannot install, and an unsigned release is loud, opt-in, and dev-only.
- If the secret is compromised: rotate the repository secret (above) and
  re-release. Live installs hold no key to revoke — they hold the
  placeholder — but every rig that pinned the key via
  `PHPDUP_UPDATE_VERIFICATION_KEY`, and every artifact built under the old
  withdrawn in-source instruction, carries the retired secret and must be
  re-pointed or replaced out-of-band. Until the roadmap lands, a leaked
  secret means forgeable manifests: treat it as a release-pipeline
  incident.

## Target selection truth (once-S99)

`self:update` reads the **stable-only** `/releases/latest` endpoint, and the
target policy now matches that truth instead of pretending otherwise:

- **`--pre` is removed** (owner ruling: remove, not wire a listing
  endpoint). It was dead code — the endpoint never lists pre-releases, so
  nothing was ever "also considered" — and the old skip-arm printed
  `To install anyway: phpdup self:update --pre`, a promise no flag could
  keep. Nothing in the shipped output ever suggests the flag again.
- **A pre-release-shaped reply is refused (exit 1).** If the stable-only
  endpoint ever answers with a `prerelease: true` shape (a proxy or mirror
  rewriting it), that is an upstream anomaly: the client fails closed and
  names the tag, offering no way through.
- **Downgrades are refused with exit 2** — the project-wide "the request
  itself is invalid" code (docs/CLI.md: 2 = invalid config), distinct from
  a runtime failure (1). `self:update` only moves forward, and the refusal
  echoes BOTH tags honestly: the release target and the running version.
  To install an older build deliberately, fetch it out of band
  (`gh release download v1.2.3`) and verify the bytes with the offline
  `--verify-*` mode above — the same documented path as any targeted
  install.
- **An equal target exits 0** as "already up to date": no transfer, no
  swap, no residue.
- **Unparseable versions never fabricate a verdict.** The gate compares
  `version_compare` cores only when both sides parse (`v` prefix optional,
  pre-release suffix honored: `1.0.0-RC1` sorts before `1.0.0`). Plain
  `version_compare('unknown', …)` returns `-1`, so feeding the
  tag-missing placeholder straight in would call every release-less reply
  a phantom downgrade; instead the placeholder stays uncomparable and the
  signature/manifest/hash legs decide, as always.

The gate runs **before** asset resolution and before the dry-run report, so
`--dry-run` previews the refusal instead of bypassing it. All of it is
pinned through the real `execute()` body in
`tests/Unit/Cli/UpdateCommandTest.php` (injected-fake-transport matrix plus
a forked-loopback real-transport leg).
