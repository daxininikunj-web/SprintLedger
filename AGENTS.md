# SprintLedger Agent Guide

## Project goals
- Preserve the existing React user interface and its current behavior while changing backend implementations.
- Keep the PHP/MySQL assessment architecture understandable to a beginner and aligned with the project's existing conventions.
- Do not add Laravel or Docker unless a later task explicitly requires it. The application must remain runnable locally on Windows.

## Coding practices
- Write readable, beginner-friendly code with clear names and small functions.
- Follow clean architecture: keep HTTP handling, business rules, database access, and UI responsibilities in appropriate layers.
- Prefer the simplest implementation that satisfies the requirement. Avoid unnecessary abstractions, dependencies, and clever shortcuts.
- Validate all input at system boundaries. Use parameterized SQL for values and apply authorization checks on the server.
- Keep secrets out of source control and avoid logging passwords, tokens, or other sensitive values.
- Preserve existing files and conventions; explain the reason for any new dependency or architectural change.

## Explain each change
For every feature or meaningful change, explain:
1. Which important files changed and what each file is responsible for.
2. The execution flow from the user interface through the server and back.
3. Which database tables and queries are involved, including how user ownership and roles are enforced.
4. The security decisions, validation, and relevant limitations.
5. How to run and verify the feature locally.
6. A short interview explanation covering the design choice and trade-offs.

## Tests and verification
- Add or update tests for behavior changes, including validation, authorization, and error cases where relevant.
- Run the relevant checks and report their exact outcome.
- Never claim functionality works unless it has been exercised by an appropriate test or manual verification. Clearly label anything that remains untested.
- Do not hide or silently ignore failed checks.

## Scope control
- Do not replace or redesign the existing React UI as part of backend work unless the user explicitly requests a UI change.
- Keep changes focused on the approved feature and do not begin broader migration work without the user's direction.
