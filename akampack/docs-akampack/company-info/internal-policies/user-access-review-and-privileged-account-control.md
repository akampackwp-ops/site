# User Access Review and Privileged Account Control

## Purpose and status
Proposed control for periodic recertification of existing access and governance of privileged accounts. Initial access requests, role assignment, provisioning, and routine offboarding are covered separately in [user-access-provisioning-and-review.md](user-access-provisioning-and-review.md). This document does not claim that a specific identity platform is in use.

## Periodic access review
1. Establish a complete, dated export of accounts and permissions for each in-scope system.
2. Confirm each account has an identifiable owner, active business purpose, appropriate role, and valid employment/vendor relationship.
3. Review dormant, duplicate, shared, orphaned, temporary, and service accounts separately.
4. Ask each system owner to approve, reduce, suspend, or revoke access; silence is not approval.
5. Record reviewer, decision, evidence, completion date, exceptions, and remediation owner.
6. Reconcile approved changes to the system and verify their completion.
7. Escalate overdue reviews and unresolved high-risk access.

## Privileged account controls
- Maintain a named inventory of administrator, root, domain, hosting, finance, repository-owner, and other elevated accounts.
- Limit privileged access to named individuals with a documented business need.
- Use separate administrator identities where supported; do not use privileged accounts for routine browsing or email.
- Require strong authentication/MFA where supported and protect recovery methods.
- Review emergency/break-glass access after every use and test its recovery procedure under controlled conditions.
- Log privilege grants, changes, elevation, failed access, and emergency use where the system supports it.
- Never store passwords, API tokens, private keys, or recovery codes in repository documents or tickets.

## Review evidence
System; review period; account identifier; person/service owner; role; privilege level; last activity where available; business justification; reviewer; decision; remediation ticket; completion evidence; exception expiry.

## Open evidence
Confirm system owners, actual account inventory, privileged-account list, MFA coverage, review cadence, exception approval, and audit-log availability. Until approved and evidenced, this remains a proposed framework.
