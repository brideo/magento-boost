---
when: tests
order: 75
description: Require tests for every change (enabled when the project already has unit tests)
---
# Test Enforcement
- Every change must be covered by a test. Write a new unit test or update an existing one in the module's `Test/Unit` directory, then run it.
- Run the narrowest set of tests that covers your change (a single file or `--filter`), not the whole suite.
- Don't remove or skip tests to make a change pass without approval.
