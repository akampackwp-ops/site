# IT Backup and Disaster Recovery Plan

## Purpose and status
Proposed framework for protecting business-critical digital records and restoring systems after outage, corruption, cyberattack, or infrastructure failure. It does not assert that AkamPack currently operates a particular backup platform.

## Scope to confirm
Website and domain administration; email; accounting and sales records; customer and supplier records; production files and recipes; quality records; shared drives; endpoint devices; cloud services; network equipment; and any production-control systems.

## Recovery planning
1. Assign a business owner and technical custodian to each system and dataset.
2. Classify criticality and define approved recovery time objective (RTO) and recovery point objective (RPO) with management.
3. Identify authoritative data source, backup method, frequency, retention, encryption, and storage location.
4. Maintain at least one protected backup copy isolated from ordinary user credentials and routine network access.
5. Apply least-privilege access, multifactor authentication where supported, and alerting for backup failures or deletion.
6. Document restoration dependencies, licenses, configuration, keys, and vendor contacts in a restricted-access register.
7. Test sample restores on a planned schedule and after major platform changes.
8. Record recovery duration, data integrity checks, gaps, and corrective actions.
9. During an incident, preserve evidence and avoid overwriting compromised systems before investigation.
10. Obtain business-owner acceptance before restored services return to production.

## System recovery register
System; owner; data classification; RTO; RPO; backup frequency; retention; encryption; isolated-copy location; restore procedure; last successful backup; last restore test; exceptions; approval.

## Open evidence
Confirm actual systems, hosting/provider contracts, backup logs, restore-test results, recovery targets, and who holds emergency credentials. Never store passwords, secret keys, or recovery codes in this public knowledge repository.


## Related control
Operational restore-test execution and evidence are covered separately in [backup-restore-and-recovery-testing.md](backup-restore-and-recovery-testing.md). This plan defines what must be protected and recovered; the companion document defines how a restore test is performed and recorded.
