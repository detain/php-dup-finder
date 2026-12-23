# phpdup on Laravel projects

Laravel codebases benefit from phpdup's framework-aware tags
(`controller-action`, `migration`, `eloquent-model`,
`repository-method`, `event-listener`, `service-provider`). The
recipes below assume a stock Laravel layout. Commands run from your
project root; `bin/phpdup` stands for the phpdup launcher however you
installed it — the checkout path or the phar on your `PATH`.

## Recommended config

`phpdup.json` at the repo root:

```json
{
  "paths":   ["app", "config", "database/factories"],
  "exclude": [
    "vendor/**",
    "node_modules/**",
    "bootstrap/cache/**",
    "storage/**",
    "database/migrations/**"
  ],
  "min_block_size": 8,
  "min_cluster_impact": 30,
  "kinds": ["method", "function"],
  "sort": "confidence:desc"
}
```

Why exclude migrations? Laravel migrations are intentionally
duplicated by design (each is a self-contained schema delta).
phpdup's `migration` tag flags them, but you usually want them
filtered out entirely.

## Targeted runs

```bash
# Just the controllers — usually the highest-leverage refactor target.
bin/phpdup analyze app/Http/Controllers --json controllers.json

# Just the repositories — find duplicated query-builder chains.
bin/phpdup analyze app/Repositories --json repositories.json
```

The `controller-action` and `query-builder-chain` tags will surface
in the JSON `pattern_tags` array per cluster.

## Service-provider boilerplate

Laravel's `register()` and `boot()` methods are notorious for
duplication. phpdup's `service-provider` + `container-registration`
tags catch them:

```bash
# Pattern tagging needs no flag: recognition runs in the refactor
# stage of every analysis and rides every report surface.
bin/phpdup analyze app/Providers --json providers.json

# Keep only the clusters tagged as container registrations:
jq '.clusters[] | select(.pattern_tags | index("container-registration"))' providers.json
```

The clusters typically carry `service-provider` /
`container-registration` in their `pattern_tags` array (the CLI
detail cards print the same list under `patterns:`), and typically
have `config-driven` holes — extract a single shared registration
helper.

## Detecting "fat controllers"

The `controller-action` + `srp-mixed-concerns` finding combination
flags controllers that mix DB calls and side-effect calls (mailer,
event dispatch). Filter the JSON for them:

```bash
bin/phpdup analyze app/Http/Controllers --json out.json
jq '.clusters[] | select(.architectural_findings[]?.code == "srp-mixed-concerns")' out.json
```

The output is a queue of high-leverage refactor candidates: extract
the side-effect path into a service / job class.

## CI gating

The provided GitHub Action gates against new clusters:

```yaml
- uses: detain/php-dup-finder/.github/actions/phpdup@<full-commit-sha>   # tag once released — never a floating branch ref
  with:
    paths: app
    config: phpdup.json
    version: <full-commit-sha>   # REQUIRED since once-S103 (no 'master' default; branch refs warn)
    fail-on-impact: 100
```

The `uses:` ref and the `version:` input must name the same
immutable ref: a released tag once the release workflow publishes one,
or — the only runnable choice today — a full commit SHA at or after the
once-S11 pin migration (the historical `v1.0.0` tag fatals at report
time; see `docs/CI.md`, "Consumer composite action").

`fail-on-impact: 100` is an illustrative starting point, not a
measured threshold — no committed `bench/` artifact profiles Laravel
impact bands, so do not trust any number quoted as "typical".
Calibrate the gate to your own tree instead: run the analysis over
`app` once with `--json` (or `--csv`), note the impact of the
largest cluster you are willing to live with today, and park the
gate just above it — then it trips only on genuinely-new big
clusters.
