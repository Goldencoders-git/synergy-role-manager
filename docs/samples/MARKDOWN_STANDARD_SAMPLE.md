# My Custom Project
# Markdown Documentation Standard

**Document ID:** MSC-DOC-001  
**Version:** 1.0  
**Status:** Proposed Standard  
**Language:** English for technical identifiers and documentation; Persian is permitted for explanatory content where appropriate.  
**Applies to:** All projects, repositories, and AI agents.

---

## 1. Purpose

This standard defines a unified documentation format for all projects managed under My Solo AI Company.

Its objectives are:

- Consistent documentation across projects.
- Clear communication between AI agents.
- Traceable decisions and changes.
- Reliable project status reporting.
- Preservation of project history.
- Prevention of unauthorized scope changes.
- Verifiable testing and implementation evidence.
- Easier project maintenance and handover.

## 2. General Markdown Rules

### 2.1 Headings

Use the following hierarchy:

- `#` Document title (one per document).
- `##` Main sections.
- `###` Subsections.
- `####` Detailed topics.

Do not skip heading levels without a clear reason.

### 2.2 Formatting

- **Bold:** Important terms and critical requirements.
- *Italic:* Explanations and emphasis.
- `Inline code`: File names, paths, commands, variables, and identifiers.
- Fenced code blocks: Source code, commands, configuration, and examples.
- `>`: Warnings, notes, and important contextual information.

### 2.3 Lists

Use `-` for unordered lists.

Use numbered lists for sequential procedures.

Use nested lists only when necessary.

### 2.4 Tables

Use tables for structured information and comparisons.

Do not use tables for long explanations or complex procedures.

### 2.5 Task Checkboxes

- `[ ]` Not started.
- `[x]` Completed.

A checked item must represent an actually completed and verified activity, not an intention.

### 2.6 Code Blocks

Always specify the language where applicable.

Examples:

```php
// PHP example
```

```powershell
Get-ChildItem
```

```sql
SELECT * FROM users;
```

```json
{
  "status": "completed"
}
```

### 2.7 File Names

- Use uppercase letters for standard document names.
- Use underscores for multiword file names where appropriate.
- Use `.md` for Markdown documents.
- Preserve existing project naming conventions when they are already established.

Examples:

- `README.md`
- `ARCHITECTURE.md`
- `DECISIONS.md`
- `TEST_REPORT.md`

---

## 3. Language and Writing Style

Documentation must be:

1. Clear and unambiguous.
2. Technically accurate.
3. Concise but sufficiently detailed.
4. Free from unsupported assumptions.
5. Understandable by both humans and AI agents.

Technical identifiers, file paths, API names, class names, commands, and error codes must remain in their original form.

Do not translate technical identifiers.

---

## 4. Document Metadata

Documents should include metadata when relevant.

Recommended format:

```markdown
# Document Title

**Document ID:** DOC-001
**Version:** 1.0
**Status:** Active
**Created:** YYYY-MM-DD
**Last Updated:** YYYY-MM-DD
**Owner:** Project Owner
```

Not every document requires every metadata field.

Do not invent ownership, approval, or completion information.

---

## 5. Standard Status Definitions

Use consistent status terminology.

| Status | Meaning |
|---|---|
| PROPOSED | Suggested, not approved |
| APPROVED | Explicitly approved |
| ACTIVE | Currently in progress |
| COMPLETED | Work completed |
| VERIFIED | Completion independently verified with evidence |
| BLOCKED | Cannot proceed due to an identified blocker |
| DEFERRED | Intentionally postponed |
| REJECTED | Explicitly rejected |
| SUPERSEDED | Replaced by a newer decision or document |
| NOT EXECUTED | Required activity was not performed |

Important:

- APPROVED does not mean IMPLEMENTED.
- COMPLETED does not automatically mean VERIFIED.
- NOT EXECUTED must never be reported as PASSED.
- BLOCKED must include a reason.

---

## 6. Standard Project Documents

The following documents are recommended for project repositories.

| File | Responsibility |
|---|---|
| `README.md` | Project introduction and usage |
| `PROJECT.md` | Scope, objectives, and boundaries |
| `ARCHITECTURE.md` | Technical architecture |
| `DECISIONS.md` | Approved decisions and their history |
| `ROADMAP.md` | Planned development |
| `CHANGELOG.md` | Implemented changes |
| `TASK.md` | Task definition and acceptance criteria |
| `REPORT.md` | Execution and progress reports |
| `TEST_REPORT.md` | Verification and testing evidence |
| `AGENT_INSTRUCTIONS.md` | Project-specific agent instructions |

Projects should only include documents that provide actual value.

---

## 7. Decision Management

All important project decisions must be documented.

Use unique and permanent decision IDs.

Example:

```markdown
## DEC-001: Minimum PHP Version

**Date:** 2026-11-16
**Status:** APPROVED
**Decision Owner:** Project Owner

### Context

The project requires a supported PHP baseline.

### Decision

The minimum supported PHP version is 8.2.

### Rationale

Improve compatibility with modern environments.

### Impact

Update compatibility requirements and relevant tests.

### Implementation Status

NOT IMPLEMENTED

### Evidence

Pending implementation.
```

Rules:

1. Only explicitly approved decisions can be marked APPROVED.
2. Agents cannot approve decisions on behalf of the owner unless explicitly delegated.
3. Existing approved decisions must not be silently modified.
4. New decisions must receive new IDs.
5. Superseded decisions must remain in the historical record.
6. Implementation status must be tracked separately from approval status.

---

## 8. Task Documentation

Every substantial implementation task must have:

- Unique task ID.
- Objective.
- Scope.
- Explicit exclusions.
- Dependencies.
- Acceptance criteria.
- Required verification.
- Execution status.

Example:

```markdown
# TASK-001: Improve Role Validation

## Objective

Improve role validation without changing existing behavior.

## Scope

- Review validation logic.
- Implement the approved correction.
- Add relevant tests.

## Out of Scope

- New features.
- Database redesign.
- Unapproved API changes.

## Acceptance Criteria

- Existing behavior is preserved.
- Invalid roles are rejected.
- Relevant tests pass.

## Verification

- [ ] Component tests
- [ ] Integration tests
- [ ] Regression tests
- [ ] Build verification

## Status

PROPOSED
```

---

## 9. Reporting Standard

Execution reports must distinguish facts, findings, assumptions, and recommendations.

Recommended structure:

```markdown
# Execution Report

**Task ID:** TASK-001
**Date:** YYYY-MM-DD
**Agent:** Agent Name
**Status:** ACTIVE

## 1. Objective

What was requested?

## 2. Work Completed

What was actually done?

## 3. Files Changed

List modified, added, and deleted files.

## 4. Verification

Describe tests and commands executed.

## 5. Results

Include actual results and evidence.

## 6. Limitations

List incomplete or unverified areas.

## 7. Risks

Identify known risks.

## 8. Pending Actions

List remaining work.

## 9. Final Status

COMPLETED / VERIFIED / BLOCKED / NOT EXECUTED
```

Reports must never claim successful verification without evidence.

---

## 10. Testing and Evidence

Testing documentation must identify:

- Test name.
- Test type.
- Execution command.
- Environment.
- Expected result.
- Actual result.
- Pass/fail count.
- Execution date.
- Relevant limitations.

Example:

```markdown
## Cypress Component Tests

**Command:** npm run test:component

**Expected:** 162/162 tests pass.

**Actual:** 162/162 tests passed.

**Status:** PASSED

## Production Build

**Command:** npm run build

**Result:** Successful.

**Status:** PASSED
```

A test must be reported as NOT EXECUTED if it was not actually run.

Build success does not substitute for test success.

Project-specific testing requirements take precedence over generic examples in this document.

---

## 11. AI Agent Operating Rules

All AI agents must follow these principles:

### 11.1 Authorization

- Do not implement unapproved features.
- Do not expand task scope without authorization.
- Do not modify approved decisions without authorization.
- Do not change dependencies or infrastructure without required approval.
- Report scope conflicts before proceeding.

### 11.2 Execution

- Inspect existing documentation before modifying code.
- Follow approved architecture and project decisions.
- Make changes limited to the authorized scope.
- Preserve existing behavior unless explicitly authorized otherwise.
- Record all meaningful changes.

### 11.3 Verification

- Never invent test results.
- Never claim an unexecuted test passed.
- Distinguish simulated evidence from real environment testing.
- Report missing infrastructure and blockers explicitly.

### 11.4 Communication

Agents must clearly distinguish:

- Facts
- Assumptions
- Findings
- Recommendations
- Approved decisions
- Pending approvals

Recommendations are not approvals.

---

## 12. Change Management

Every meaningful change must be traceable.

A change record should include:

- Change ID or related Task ID.
- Date.
- Description.
- Files affected.
- Reason.
- Authorization reference when applicable.
- Verification result.

Never overwrite historical records in a way that destroys decision history.

Use Git to preserve the actual file-change history.

---

## 13. Cross-Project Compatibility

This standard defines common documentation practices, not a universal technical architecture.

Each project may define additional requirements for:

- Programming languages.
- Frameworks.
- Testing tools.
- Build systems.
- Security policies.
- Deployment.
- Database architecture.
- Agent permissions.

Project-specific rules may extend this standard but must not silently contradict its authorization and evidence principles.

When a conflict exists, report it to the Project Owner.

---

## 14. Final Documentation Quality Checklist

Before completing a documentation task:

- [ ] Document has a clear title.
- [ ] Heading hierarchy is consistent.
- [ ] Technical identifiers are accurate.
- [ ] Status values are correct.
- [ ] Dates and references are valid.
- [ ] Decisions are traceable.
- [ ] Approval is not assumed.
- [ ] Testing claims have evidence.
- [ ] Incomplete work is disclosed.
- [ ] No historical decision has been silently removed.
- [ ] No unauthorized scope expansion is documented as approved.

---

## 15. Standard Governance

**Document ID:** MSC-DOC-001

**Version:** 1.0

**Status:** PROPOSED

This standard becomes ACTIVE only after explicit approval by the Project Owner.

Future revisions must:

1. Have a version number.
2. Document the reason for revision.
3. Identify affected projects.
4. Preserve historical decisions.
5. Receive the required authorization.

**End of Standard.**