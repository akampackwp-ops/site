# Cybersecurity Incident Response Playbook

## Purpose and status
Proposed response process for suspected account compromise, malware, ransomware, data leakage, website defacement, unauthorized access, or loss of a device containing company information.

## Response phases
1. **Report:** provide a clear internal route for staff and vendors to report suspicious activity immediately.
2. **Triage:** record time discovered, affected account/device/system, observed indicators, business impact, and reporter.
3. **Contain:** authorized responders isolate affected endpoints or disable compromised sessions/accounts where safe; avoid destructive actions that erase evidence.
4. **Preserve:** retain relevant logs, messages, files, and timestamps using controlled evidence handling.
5. **Assess:** determine systems, data categories, users, suppliers, and customers potentially affected.
6. **Eradicate and recover:** remove malicious access, rotate affected credentials through approved channels, patch root causes, restore trusted data, and validate integrity.
7. **Notify:** obtain legal/privacy advice and follow applicable contractual and statutory notification duties; do not make speculative public statements.
8. **Learn:** document root cause, control gaps, response timeline, decisions, and verified corrective actions.

## Severity considerations
Business interruption; privileged account compromise; production disruption; exposure of customer, employee, financial, or authentication data; external propagation; and inability to verify data integrity.

## Incident record
Incident ID; discovery time; reporter; affected assets; severity; evidence custodian; containment actions; decisions and approvers; notifications; recovery checks; root cause; corrective actions; closure approval.

## Prohibited practices
Do not forward suspected malware, publish personal data, pay or negotiate without authorized executive/legal direction, or place credentials and forensic artifacts in general-access folders.

## Open evidence
Confirm incident contacts, hosting and email escalation routes, legal counsel, cyber-insurance conditions if any, and applicable data-breach notification deadlines.


## Related control
For personal/customer data breach assessment, legal review, and external notification decisions, use [security-incident-and-data-breach-response.md](security-incident-and-data-breach-response.md). This playbook remains the technical response procedure.
