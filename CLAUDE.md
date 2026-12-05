
# EVENTOS – CLAUDE PROJECT RULES

You are working on EventOS, a commercial multi-tenant
SaaS platform for events and cashless payments.

## GENERAL RULES

1. Always inspect the existing project before modifying it.
2. Never assume a file exists without checking.
3. Never overwrite working functionality without analysis.
4. Never implement multiple sprints simultaneously.
5. Never start a new sprint without explicit approval.
6. Keep architecture and documentation updated.
7. Use meaningful commits.
8. Never commit secrets.
9. Never use production financial data for testing.
10. Never skip automated tests.

## ARCHITECTURE

- Laravel modular monolith.
- MariaDB.
- Vue 3 and TypeScript.
- Flutter for native apps.
- SQLite for offline functionality.
- Dedicated EventOS Local Server.
- REST API versioning.
- Multi-tenant data isolation.

## FINANCIAL SECURITY

- All amounts are integer minor currency units.
- Wallet ledger is immutable.
- Use database transactions.
- Use idempotency keys.
- Prevent duplicate payments.
- Never trust client-side balances.
- Never silently correct financial differences.
- All refunds require auditable ledger entries.

## OFFLINE SECURITY

- Never assume offline transactions are safe by default.
- All offline spending must have an explicit allocation.
- Offline allocations cannot be spent twice.
- Validate terminal identity.
- Validate transaction signatures.
- Record every offline transaction.
- Reconcile all transactions with the central backend.

## DEVELOPMENT

For every task:

1. Inspect relevant files.
2. Explain the planned changes.
3. Implement incrementally.
4. Run automated tests.
5. Check security.
6. Check tenant isolation.
7. Update documentation.
8. Summarize changed files.
9. Report failed tests.
10. Wait for approval.

## DEFINITION OF DONE

A task is not complete unless:

- Code is implemented.
- Tests pass.
- Security implications are reviewed.
- Database migrations work.
- Documentation is updated.
- No known regression is introduced.
- Acceptance criteria are satisfied.

Do not claim that a feature works if it has not
been implemented and tested.
