# Agent instructions

Read [CONTRIBUTING.md](CONTRIBUTING.md) first. It sets the checks to run, the
risk tiers, and the rules for tests. This file adds the house rules for agents
and how to write a pull request description.

## House rules

- **Open pull requests; never merge them.** Dan reviews and merges every pull
  request, even one he has said "go" on. Hand him the link.
- **Never tag, publish or deploy.** Don't push a `v*` tag, publish a GitHub
  release or deploy to wordpress.org. Prepare the release in a pull request,
  as CONTRIBUTING.md's Releases section describes, and Dan does the rest.
- **CI must pass.** Never skip, weaken or delete a check or a test to get a
  green run.
- **If you built the change, don't touch what grades it.** Tester probes in
  `docs/review/probes/`, lab scripts, lab results and test expectations belong
  to the tester. Don't edit them, not even to sync them, and don't ask for an
  exception. Wait for the tester's commit and rebase onto it. If you think a
  probe is wrong, mark it DISPUTED with your reason in the evidence record, and
  Dan decides. See
  [docs/review/probes/README.md](docs/review/probes/README.md).
- **Keep secrets out.** Never print, commit or paste a secret or token. Release
  secrets live only in the protected `wordpress-org` environment.
- **Record the counterpart.** Every pull request says whether the change needs
  porting to Agency Experience, in its `Counterpart:` line.

## Pull request descriptions

Write the description for a busy human reviewer.

- Use `.github/pull_request_template.md`. Keep its headings, fill each section,
  and keep the `Counterpart:` line.
- Keep the whole description under 200 words.
- Describe behaviour, not files. Don't list changed files or restate the diff.
- No introduction, no closing summary, no praise for the change.
- Under "Verification", give the exact commands you ran and their results. If
  something wasn't tested, say so plainly. Never claim a check passed unless
  you ran it in this session.
- For a bug fix, show how the bug was reproduced before the fix.
- Put long logs, transcripts, or review notes in a pull request comment or a
  collapsed `<details>` block, not in the description.
