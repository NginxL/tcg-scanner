# Security policy

## Supported versions

Security fixes go into the latest release and the `master` branch. Older releases are not patched.

## Reporting a vulnerability

Please do not open a public issue for a security problem.

Use GitHub's private vulnerability reporting instead: open the **Security** tab of this repository and choose
**Report a vulnerability**. Include the affected version or commit, the steps to reproduce, and the impact you expect.

This is a hobby project maintained in spare time. You can expect a first answer within a week. Fixes for confirmed
issues are published together with a short advisory, and reporters are credited unless they prefer otherwise.

## Scope

In scope: the application code, the Docker images built from this repository, and the default configuration of
`compose.yaml` with `compose.prod.yaml`.

Out of scope:

- The development stack (`make start`, `compose.override.yaml`). It enables debug mode and the Symfony profiler and
  must not be reachable from untrusted networks.
- Vulnerabilities in third-party services (Voyage AI, MongoDB) or in dependencies without a fix upstream. Please
  report those to the respective project.
