# GDPR RV-06 Legal Sign-off

Status: **PENDING LEGAL SIGN-OFF**  
Owner: Legal / privacy counsel (not Engineering)  
Product: `siro/gdpr-requests` (Free)

Engineering can provide implementation and forensic evidence, but cannot
provide the legal approval represented by RV-06. This document is the sign-off
record to complete with counsel before claiming GDPR compliance.

## Decision requested

Approve the erasure/retention rules implemented by `siro/gdpr-requests`,
including:

- orders, invoices, payments, credit memos and financial evidence are retained;
- addresses are deleted, consent proof is retained, reviews are anonymised;
- loyalty balances are forfeited while the ledger is retained;
- affiliate unpaid commission is forfeited and paid commission is retained;
- request history and audit events are retained as compliance evidence;
- legal-hold and active gift-credit balances block erasure.

## Evidence prepared by Engineering

- Implementation: `backend/app/Extensions/Siro/GdprRequests/`
- Request workflow: `GdprRequestsService` state machine, 30-day SLA.
- Erasure dry-run and per-entity rules: service tests and README.
- Guest verification: hashed single-use token, 7-day expiry, resend limits.
- Export files stored outside webroot and delivered through a download route.
- Scheduler: expire, auto-close, export cleanup and retention purge.
- Admin queue, settings, mail templates and audit events.
- UAT: `docs/qa/UAT.md`; GDPR feature tests in `backend/tests/Feature/ExtensionGdprRequestsTest.php`.

## Evidence still required from Legal

- [ ] Lawful basis/bases documented for each request type and region.
- [ ] Retention schedule approved (financial records, consent proof, audit log).
- [ ] Data Processing Agreement / subprocessor list approved.
- [ ] International transfer position approved, if applicable.
- [ ] Erasure exceptions (legal hold, tax/accounting, gift credit) approved.
- [ ] Customer-facing privacy notice and erasure wording approved.
- [ ] Named legal approver and effective date recorded.

## Sign-off

Legal approver name: ______________________  
Role: ______________________  
Date (UTC): ______________________  
Decision: [ ] Approved  [ ] Approved with conditions  [ ] Rejected  
Signature / ticket reference: ______________________

Conditions or exceptions:

______________________________________________________________________
