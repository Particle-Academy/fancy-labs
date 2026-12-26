# Security policy

Report vulnerabilities privately to **security@particle.academy**, the reporting
channel in the [organisation security policy](https://github.com/Particle-Academy/.github/blob/main/SECURITY.md).
Include the affected revision, impact and a minimal reproduction. Do not put
unreleased security details in public issues, pull requests or discussions.

This application is a trusted local management tool. Its web interface acts as
the configured owner and must not be exposed to an untrusted network. Publishing
the source does not turn it into a multi-user hosted service.

The database guard, candidate provenance checks, approval boundaries and spend
limits are part of the security contract. Reports about those boundaries belong
in the same private channel. Never include credentials, private deployment data
or signing keys in a report.
