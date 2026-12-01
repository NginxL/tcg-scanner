## What and why

<!-- One or two sentences. Link the issue if there is one: "Closes #123". -->

## Checklist

- [ ] One topic per pull request; the commit messages follow Conventional Commits
- [ ] Tests added or updated for changed behaviour (a security fix has a test that fails without the fix)
- [ ] `make quality` passes
- [ ] `make test c='--testsuite="Project Test Suite"'` passes (and the `E2E` suite, if the scan page changed)
- [ ] `CHANGELOG.md` has an entry under `[Unreleased]` for user-visible changes
- [ ] No card data, card artwork or real card names in code, tests, fixtures, screenshots or the description
- [ ] No secrets committed
