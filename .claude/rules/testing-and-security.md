---
description: "The unit and E2E suites, the test DB, the Claude mock, CI jobs, Dependabot triage, SECURITY.md and security.txt."
paths:
  - "tests/**"
  - "phpunit.dist.xml"
  - "phpunit.e2e.xml.dist"
  - ".github/**"
  - "config/services_test.yaml"
  - "SECURITY.md"
  - "src/Controller/SecurityTxtController.php"
---

# Testing, CI and security policy — behavioral notes

Moved verbatim out of the root `CLAUDE.md` on 2026-10-12 so it loads when you touch
the files above. The root file's rule applies here unchanged: update this file in the
same PR as any change to the behavior it describes.

## Testing & CI
- **Unit / functional** (`tests/`, `phpunit.dist.xml`): `vendor/bin/phpunit` — fast, no
  browser; **excludes `tests/E2E`**.
- **Browser E2E** (`tests/E2E/`, `phpunit.e2e.xml.dist`): Symfony **Panther** + headless
  Chrome — `vendor/bin/phpunit -c phpunit.e2e.xml.dist`. Covers login/auth, invite
  registration, dashboard, meal photo→clarify→save (+ portions), favorites, supplements,
  health-metric CSV import, trends, symptoms, goal setup (chat→confirm), settings,
  API-token ingestion, and admin access control. `tests/E2E/E2ETestCase` truncates + seeds
  a per-test user and clears cookies between tests (Panther reuses one browser).
  - ⚠️ **Set `ANTHROPIC_API_KEY` to any value before a local run**
    (`ANTHROPIC_API_KEY=ci-test-key vendor/bin/phpunit -c phpunit.e2e.xml.dist`). Claude
    is mocked in `test`, but the container still reads the variable and neither `.env`
    nor `.env.test` defines it. Without it every test that boots the container fails with
    "Environment variable not found", and the half-finished runs then cascade into
    database lock timeouts that look like a different problem. CI sets it in the workflow.
  - ⚠️ **One browser-suite run at a time per machine.** Every checkout and worktree
    shares the `nutrition_test` database, Panther's port 9080 and chromedriver's 9515, and
    each run truncates and reseeds the tables, so two at once fail with lock wait timeouts
    and "element not found" (2026-12-21: a review's run and a fix's run broke each other
    twice). Check with `pgrep -af "phpunit -c phpunit.e2e"` first.
  - The suite **also** holds a few **in-process `WebTestCase`** tests (not Panther —
    KernelBrowser/CommandTester) that need the **real DB** but no browser, kept here so
    they run in the DB-having e2e job and stay out of the DB-less unit job:
    `WelcomeEmailTest` (mail), `BetaGrandfatheringTest` (command + invite redemption +
    admin form), `AccountDeletionTest` (grace-period request/cancel + banner, "start
    fresh" data wipe, full account purge), `PurgeDeletedAccountsCommandTest`
    (dry-run/apply/cutoff), `AttributionTest` (UTM capture + the admin-only counts
    endpoint, incl. bearer-token calls), `SettingsHubTest` (hub renders every category,
    collapsed navbar link), and `AdminUsersListTest` (search narrows the list,
    pagination splits across pages, the plan/activity/status filters narrow correctly
    — incl. effective-tier where a comped-Loop+/stored-Free user files under Loop+ —
    filters survive a page boundary, and a dropdown row action still round-trips). They
    reuse `tests/E2E/DbResetTrait` for the schema reset.
  - ⚠️ **Two Symfony 8.2 test-client changes (2026-12-21) bite these tests.**
    1. **An EntityManager fetched before a request goes partly stale after it.** The
       client boots a new kernel before each request after the first (that isn't new),
       and since 8.2 a repository from the old manager is bound to a third manager, so the
       old manager's `clear()` doesn't reach it: a second read of an entity returns the
       object as it was, and changes to an entity loaded through it aren't flushed. The
       old manager's DQL, raw SQL and `persist()` of new entities still reach the database.
       Rule: after a request, fetch the manager again with `DbResetTrait::freshEm()` (the
       current kernel's manager, cleared) before reading or writing. Every
       `$em->clear()` in the in-process tests became `$em = $this->freshEm()` at the
       upgrade: 17 tests in 9 files had failed, and about 35 more passed only because
       they read each entity once.
    2. **The mailer assertions (`assertEmailCount`, `getMailerMessage`) cover every email
       the client has sent**, not just the last request's, because the mailer's message
       logger is now kept across kernel restarts (`kernel.test_state`). A new
       `createClient()` starts the count again. Count cumulatively, and take the newest
       message on purpose (`getMailerMessage($n)` or the last of `getMailerMessages()`),
       since `getMailerMessage()` alone returns the first.
- **Config tests** (`tests/Config/`): plain `TestCase`s that assert an invariant of the
  project's own config files that no runtime test can reach. `MonologHandlerPathsTest` parses
  the YAML, because the container under test is `test` and the config that matters is
  `prod`: no two handlers in an env block may share a `path` (see **Logging (prod)**).
  `SymfonyLineCheckTest` covers `composer.json` and `composer.lock`: the line check script,
  and a `conflict` entry for every indirect Symfony component (see the Symfony release-line
  note under **Dependency security**).
- **Dedicated test DB `nutrition_test`:** the `when@test` block in
  `config/packages/doctrine.yaml` appends `_test`, so `.env.test.local`'s `DATABASE_URL`
  keeps base name `nutrition`.
- **Claude is mocked** in `test`: `tests/Http/FakeAnthropicResponder` (a `MockHttpClient`
  response factory wired in `config/services_test.yaml`) replaces the HTTP client in
  `AnthropicClient` — the one module that calls the Messages API, so that single swap
  covers every Claude surface — deterministic,
  zero tokens, no network. It can also **simulate upstream failures**: putting its
  `FAIL_ALWAYS` / `FAIL_ONCE` const markers in the meal **notes** (which flow into the
  analysis prompt) makes the vision call 500 — every time, or only the first call after
  `resetFailureTrigger()` — used by `MealAnalysisRetryTest`.
- **chromedriver:** fetched by `vendor/bin/bdi detect drivers` into a gitignored
  `./drivers/` (version-matched to the installed Chrome; Panther auto-finds it there).
  Don't `brew install chromedriver` (it drifts from the Chrome version).
- **CI** (`.github/workflows/ci.yml`, on pushes to `main` and PRs into `main` or `dev`): a
  **`unit`** job (the Symfony line check, cs-check, `lint:container`, unit phpunit) + an
  **`e2e`** job (MariaDB 10.11 service, Chrome + bdi driver, migrate the test DB, run the
  Panther suite), plus the self-host stack build. **Rulesets:** "Protect main" requires a PR
  and the checks "Unit tests + lint", "Browser E2E (Panther)" and "Self-host stack builds and
  boots"; "Protect dev" requires a PR and "Unit tests + lint" (added 2026-11-09, so a PR that
  fails the Symfony line check or the unit suite can't merge into `dev`). The browser and
  self-host checks are enforced at the `dev` → `main` PR.
  - **cs-check is PHP_CodeSniffer 4 (since 2026-12-21, from 3.13).** 4.0 changed the exit
    codes to bit flags: 0 when nothing is left to report, 1 = auto-fixable issues remain,
    2 = issues that aren't auto-fixable remain (a line-length warning is one), so 3 = both,
    and 16 = processing error (bad flag, missing path or standard); phpcbf adds 4 when a fix
    fails. Checked at the upgrade with a probe file each: a line-length warning alone, a
    trailing-space error and a non-PascalCase class all make `composer cs-check` exit
    non-zero, so CI still fails on warnings. `composer cs-fix` (phpcbf) now exits 0 when it
    fixed everything, where 3.x exited 1. The ruleset (`PSR12` plus one line-length exclusion) needed no change: none of
    4.0's removed sniffs or renamed error codes appear in it, and the codebase was clean.
- **Dependency security (Dependabot + scheduled audit, added 2026-07-03):** the repo's
  GitHub security **alerts** were already enabled; **`.github/dependabot.yml`** turns them
  into weekly update **PRs** (composer + github-actions ecosystems; routine composer
  minor/patch bumps in one PR, actions in another, security fixes always individual) that normal CI validates.
  A separate scheduled workflow (**`.github/workflows/security-audit.yml`**, Mondays +
  `workflow_dispatch`) runs **`composer audit --locked`** against `main` — deliberately
  **not** a PR gate, so a brand-new advisory in an unrelated package can't block a feature
  PR; on failure GitHub emails the workflow's last committer, and the fix is usually just
  merging Dependabot's PR. That email looks like any other "Run failed" notice (the
  2026-12-01 and 2026-12-07 ones were cleared away unread), so since 2026-12-09 a failing
  run on `main` also **opens an issue labelled `security-audit`** (or comments on the open
  one) and the next passing run closes it: `.github/scripts/audit-issue.sh`, run by a
  separate `tracking issue` job that alone holds `issues: write`. (Server-side OS/PHP patching is apt's territory — verifying
  `unattended-upgrades` on the VPS is a roadmap item, not repo process.)
  - **Version-update PRs target `dev` (2026-09-18):** both ecosystems carry
    `target-branch: dev`, so the weekly batch goes through the dev → main flow instead of
    around it. ⚠️ Dependabot reads its config from the DEFAULT branch, so this only takes
    effect once it reaches `main`; until then retarget a stray PR with
    `gh pr edit <n> --base dev`. **Security-update PRs always target `main` regardless.**
    CI's `pull_request` trigger was `[main]` only, so a PR into `dev` ran no checks at
    all — it is now `[main, dev]`, because green CI is the gate for the batch (step 3).
  - **Actions are pinned to commit hashes (2026-12-23):** every `uses:` in
    `.github/workflows/` names a full hash with its version in a comment, because whoever
    controls a tag can move it. `tests/Config/WorkflowPinsTest` fails on a tag. Dependabot
    updates the hash and the comment together, in one grouped PR. Both ecosystems also have
    a 7-day `cooldown`: a release is proposed once it's a week old. Composer security
    updates don't wait. ⚠️ GitHub raises **no security alert for an action pinned to a
    hash**, so a fix for one arrives as an ordinary weekly update, after the cooldown. The
    Monday security audit makes up for it: its `pinned GitHub Actions` job runs
    `.github/scripts/audit-actions.sh`, which looks each action up in GitHub's advisory list
    by the version in its comment, after checking that the hash is that version's. A hit
    opens the same `security-audit` issue. Then change that pin by hand: the hash and the
    comment. `tests/Config/AuditActionsScriptTest` covers the script.
  - **Moved to this repo (2026-10-20):** while `nouriloop-app` was a mirror of the private
    `nouriloop` repo (2026-10-11 → the 2026-10-19 Linode cutover), `dependabot.yml` was
    `export-ignore`d, its vulnerability alerts were off and `security-audit.yml` was disabled
    here, and all dependency work happened in the private repo. With that repo archived, this
    is the live repo: the config is back, and Dependabot alerts, Dependabot security updates
    and the Monday audit workflow are switched on for `nouriloop-app`.
  - **Weekly triage process for the Dependabot batch** (~15 min, manual — the repo's
    `allow_auto_merge` setting is off, so there's no auto-merge-on-green):
    1. **Triage by ecosystem.** `github-actions` PRs are CI-only — no prod impact, no
       deploy. `composer` PRs change the app runtime and **don't reach prod until the
       next deploy**, so plan one after merging.
    2. **Security-labeled PRs first** (always individual, never grouped). Merge promptly
       once CI is green — these are what the Monday `composer audit` would start
       failing on.
    3. **Grouped minor/patch composer PR:** green CI (full unit + e2e suites) is the
       gate; skim the bump list for awareness and merge. No local testing for
       patch-level bumps.
    4. **Major bumps:** for *actions*, green CI is usually sufficient evidence because
       a PR's workflow run executes the PR's own workflow file — the bumped action
       already ran inside the passing check. **Exception:** steps gated on
       `if: failure()` (the `upload-artifact` Panther-screenshot step) are *not*
       exercised by a green run — skim those release notes instead of trusting the
       check. For *composer* majors, read the upgrade notes and run the e2e suite
       locally first; treat as a small project, not a rubber stamp.
    5. Merge in any order; if a PR falls behind after another merges, comment
       `@dependabot rebase` on it.
  - ⚠️ **Symfony stays on one release line: 8.2 since 2026-12-21** (7.4 LTS from
    2026-11-09 until then). Dependabot doesn't apply Flex's `extra.symfony.require`, so its
    grouped bump 24f2559 moved 14 indirect components to 8.1. A local `composer update`
    then refused to resolve them, which nearly blocked the 2026-11-09 security update (#33
    had to run with `SYMFONY_REQUIRE='7.4.*|8.1.*'`). The mix was settled back on 7.4 in
    the follow-up PR (#34), with two guards, both still in place:
    1. **`conflict` entries in `composer.json`** (`">=9.0"` now, `">=8.0"` on 7.4) for
       every framework component that isn't a direct `8.2.*` requirement. Composer itself
       then can't resolve one onto the next major, with or without Flex, so Dependabot
       can't either. A dry run without plugins moved 20 Symfony packages to 8.x without
       them, and none with them. `SymfonyLineCheckTest` fails when an indirect component
       in the lock has no entry.
    2. **`scripts/check-symfony-line.php`**, the first step of CI's `unit` job: fails when
       any framework component in `composer.lock` is off the line. This is the backstop.
    ⚠️ **The line no longer waits for a long-term-support release.** John's rule
    (2026-12-21): dependencies stay on their newest major, and one is held back only while
    the next is incompatible with another dependency, written down with which one. So a
    Dependabot PR that moves a direct Symfony requirement to a new line (8.3 arrives as
    part of the grouped minor/patch PR, 9.0 as one PR per component) is the signal to
    move the whole line, not to ignore it: close it and redo the upgrade locally,
    changing `extra.symfony.require`, every `8.2.*` requirement and the `conflict`
    entries together (the tests read the line from `composer.json`). 8.2 isn't
    long-term support: its maintenance ends in July 2027, so 8.3 (May 2027) is due by
    then. If a grouped PR goes red on the check for some other reason, don't throw away
    its other bumps: redo the group locally with `composer update` (Flex applies the
    line) and add a `conflict` entry for whatever drifted. A Symfony package with its own
    version numbers goes on the script's skip list, which `SymfonyLineCheckTest` reads
    from the script. The test also fails when a direct Symfony requirement is loosened
    off the line (e.g. `^8.2|^9.0`).
    - **What the 8.2 upgrade changed in code:** `UserChecker::checkPostAuth` takes the
      optional `?TokenInterface $token` Symfony 8 adds, and `User`'s empty
      `eraseCredentials()` is gone because `UserInterface` no longer declares it. PHP's
      floor rose to 8.4 (production, CI and the Docker image were already on it). The
      Flex recipe updates for 8.2 weren't applied; they're optional and would be their
      own change.
    - ⚠️ **The 8.2 recipe for `symfony/security-csrf` adds
      `config/packages/csrf_protection.yaml`, and it was deleted on purpose.** It makes
      `authenticate`, `logout` and `switch_user` stateless in every environment, which
      would add to `config/packages/csrf.yaml` rather than replace it, and switch the
      `test` environment off the session tokens that file keeps there on purpose
      (`auth-and-mail.md` ▸ Forms & CSRF). `symfony.lock` records the recipe as
      installed, so Flex won't put the file back unless a recipe install is forced.
  - ⚠️ **An alert does not guarantee a PR — triage the alert list, not the PR list**
    (learned 2026-08-10, `squizlabs/php_codesniffer` CVE-2026-67434). Both repo toggles
    were on (`automated-security-fixes` `enabled`, `vulnerability-alerts` 204), the alert
    was raised 2026-08-08, and **no Dependabot PR ever appeared** — two days later the fix
    was still a manual `composer update squizlabs/php_codesniffer` on a hand-cut branch.
    Step 2 above ("merge the security PR") silently does nothing when there is no PR, so
    the alert would have sat until the Monday `composer audit` failed. The authoritative
    list is the alerts endpoint, not the PR page:
    ```
    gh api "/repos/john-c-houser-tech/nouriloop-app/dependabot/alerts?state=open"
    ```
    Suspected cause (unconfirmed): the manifest constraint already admitted the patched
    version (`^3.13.5` → 3.13.6), making it a **lock-only** fix. Treat any advisory whose
    fix is inside the existing constraint as one Dependabot may not raise for you.
- **Security policy (`SECURITY.md`, added 2026-08-10):** supported-version statement
  (the release deployed to app.nouriloop.com and, since PR 10 on 2026-10-15, the latest release on a
  self-hosted copy — never a backport; software flaws found on a self-hosted copy come here, a
  copy's own server/settings/data go to its operator via its security.txt; the self-hosting
  package is in scope), the `info@nouriloop.com`
  reporting path with timelines a solo developer can actually honor, scope in/out, and
  testing rules written around the fact that **real users' health data is in the system**
  (own-account-only, stop-on-incidental-access, minimum-proof).
  - ⚠️ **`SECURITY.md` isn't where the researchers it addresses will look.** This repo is
    public (the live repo since the 2026-10-19 cutover; the private `nouriloop` repo is
    archived), but someone probing app.nouriloop.com has no reason to find it. The file
    documents the process; it is **not** the main way for an outsider to find the contact
    address.
- **On a self-hosted copy** `security.txt` names the operator (`OPERATOR_EMAIL`) or 404s
  without one (`branding.md`); everything below describes the hosted service's file.
- **RFC 9116 `security.txt` (`SecurityTxtController`, added 2026-08-10)** — served at
  `/.well-known/security.txt`, `PUBLIC_ACCESS` in `security.yaml`, covered by
  `tests/E2E/SecurityTxtTest`. ⚠️ **This route, not `SECURITY.md`, is NouriLoop's
  primary disclosure path** (see above for why). A controller rather than a static
  `public/` file for RobotsController's reasons: firewall-covered, testable, and
  `Canonical` stays correct across environments. It carries the testing rules **inline**
  in the comment block, because whoever reads it may read nothing else we've written —
  a contact address with no rules attached invites the "I dumped your user table to
  prove it" report.
  - ⚠️ **`Expires` is a fixed date, and `SecurityTxtTest::testExpiresIsNotAboutToLapse`
    fails 30 days before it.** RFC 9116 treats a lapsed file as stale, and an expired
    security contact reads as an abandoned project — worse than publishing none. A
    rolling `now + 1 year` would never expire, which defeats the field's purpose *and*
    means nothing ever prompts a review. So the staleness is made **loud**: CI goes red
    a month out, and the fix is to bump `EXPIRES` and re-confirm `info@` reaches a human.
    **That failing test is the entire annual review** — same principle as the daily
    digest sending on quiet days. Widening the window instead of bumping the date
    defeats the whole mechanism.
  - **`Policy:` links `SECURITY.md` on `main` in this repo** (added 2026-10-11, when
    `nouriloop-app` was still a public mirror; omitted before because a 404 inside a
    security.txt is worse than an absent optional field). `main` trails `dev` between
    John's merges, and a researcher may read security.txt and nothing else, which is why
    the inline rules stay. If the repo ever moves, update `POLICY` (pinned by
    `SecurityTxtTest::testPolicyPointsAtThePublicSecurityMd`).
