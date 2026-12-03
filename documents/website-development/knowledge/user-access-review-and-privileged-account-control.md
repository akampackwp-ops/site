# User Access Review and Privileged Account Control

## Purpose and status
Proposed governance for access to company email, website, hosting, GitHub, finance, sales, production, quality, and shared information systems. It does not claim that any specific identity platform is in use.

## Access lifecycle
1. A manager requests access for a defined business role and duration.
2. The system owner approves the minimum permissions needed.
3. IT or the authorized administrator provisions an individual account; shared accounts are avoided.
4. Privileged access is limited to named administrators and protected with strong authentication.
5. Temporary/vendor access has an expiry date and sponsor.
6. Role changes trigger prompt access adjustment.
7. Departures trigger timely revocation of sessions, tokens, keys, devices, and physical access.
8. Review privileged accounts and sensitive permissions on a defined schedule.
9. Log and investigate unusual access, failed logins, and privilege changes.
10. Retain approval and review evidence.

## Access matrix fields
Person/role; system; access level; business justification; requestor; approver; provisioned by; start/end date; MFA status; last review; last login where appropriate; revocation date; evidence.

## Control requirements
Use individual identities, least privilege, separate administrator accounts where supported, secure secret storage, and documented emergency access. Never put passwords, API tokens, private keys, or recovery codes in repository documents or tickets.

## Open evidence
Confirm system owners, actual user list, role model, MFA coverage, offboarding SLA, access review cadence, and audit-log availability.
