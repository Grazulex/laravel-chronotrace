# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [v0.5.0] - 2026-12-02

### Security

- Tests generated with `chronotrace:replay --generate-test` write every trace value as an escaped PHP literal, sanitise comments and file names, and only accept standard HTTP methods. See [GHSA-32mv-3hfv-gc37](https://github.com/Grazulex/laravel-chronotrace/security/advisories/GHSA-32mv-3hfv-gc37).
- Scrubbing covers credential headers (request and response, `Set-Cookie` included), URLs and query strings, JSON response bodies, SQL bindings, exception messages and outgoing HTTP calls; a sensitive key is masked whatever its value type. See [GHSA-4vh8-xg3w-hwfh](https://github.com/Grazulex/laravel-chronotrace/security/advisories/GHSA-4vh8-xg3w-hwfh).
- Bundles are extracted into private, random temporary directories.

### Upgrade notes

- Existing traces are not re-scrubbed: purge them, and check that no generated test containing credentials has been committed.
- Masked outgoing HTTP headers are now `["[SCRUBBED]"]` (array) instead of `"[SCRUBBED]"`.
