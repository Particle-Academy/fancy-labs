# Git adapter rate-limit coverage

New Git adapter captures use scenario version 2. GitHub is tested with a primary
403 carrying zero remaining quota and a future reset, a secondary-limit 403
carrying Retry-After while primary quota remains, and the existing permission
403 with quota left. The rate-limited cases must return `rate_limited` after one
GET within the existing 1,500 ms bound; a plain 401 or 403 remains `auth`.

The provider references are [GitHub REST rate limits](https://docs.github.com/en/rest/using-the-rest-api/rate-limits-for-the-rest-api#exceeding-the-rate-limit),
[GitLab status codes](https://docs.gitlab.com/api/rest/troubleshooting/#status-codes)
and [Bitbucket Cloud rate-limit troubleshooting](https://support.atlassian.com/bitbucket-cloud/kb/bitbucket-cloud-rate-limit-troubleshooting/).
GitLab and Bitbucket retain their existing 429 cases. A GitHub-specific 403
shape is not imposed on them.

The original document is preserved as `lanes/git-adapter/scenarios-v1.json`.
Captures without a `scenario_version` field were made against that document;
they are judged with it. New captures record the version their children read.
Unknown versions are refused. Historical captured observations are unchanged,
and the tests retain their pinned findings for those earlier adapter commits.
Synthetic unit mutants are distinct from real release-control captures.

The GitHub brief amendment preserves the previous approved words and evidence,
requests approval for a new revision, and carries the benchmark membership and
zero-paid reference lane. It does not approve the revision itself. Unexpected
authored criteria cause a refusal instead of being overwritten. Fresh databases
that already drafted the new words do not create a duplicate revision.

A driver that exits nonzero cannot produce a clean capture merely by leaving
JSON behind. Its JSON and logs remain available, and the capture records the
failure. Likewise, a failed coverage conversion supplies no package credit.
These checks keep a release-control score from hiding a failed subprocess.

The same exit guard and retained converter logs cover Node Sidecar, Passkeys,
Cowork, HTTP Guard, kit-site SSR, copilot SSR/relay and Laravel Jobs. A failed
conversion stops the lane; Sidecar records failure and still completes its leak
scan and scratch-token cleanup. HTTP Guard's normaliser records an error on
nonzero exit even when it wrote valid JSON. Document and flow runtimes already
reject nonzero exits through LaneProcess before decoding JSON.

Historical coverage JSON cannot establish that its converter exited zero.
Certificate audits must distinguish explicit exit logs from missing evidence;
the new guard does not retroactively manufacture that evidence.

This change adds lab coverage, not adapter fixes. Scores for released adapters
must identify the exact release source/artifact, use the local fake provider,
and distinguish an isolated control from an official lab run or certificate.
Any adapter failures are reported to the release owner. No latency limit or
dependency constraint is changed.
