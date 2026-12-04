# Team Responsibilities, System Improvements, and Machine Learning Roadmap

Date: 20 November 2026  
Project: Blood Repository and Donor Monitoring System  
Subject: Application Development & Emerging Technologies  
Status: Proposed improvements and team assignments for discussion

This document records the suggested improvements, responsibilities, ML scope, and possible new system names. It does not authorize production deployment, introduce approved medical policy, select a final name, or claim that the proposed ML features are implemented.

## 1. Current foundation

The connected system already includes:

- Session authentication and server-enforced permissions.
- Explicit Red Cross staff assignments and separate clinical grants.
- Donor profiles, donation history, and recorded donation counts.
- Controlled inventory, expiry ordering, spoilage states, and stock alerts.
- Restricted clinical records, independent review, and correction history.
- Donation-to-unit traceability.
- Aggregate reports and CSV exports.
- Explicit administrator-published public availability snapshots.
- Staff-account administration and password-change/reset-token workflows.
- Restricted audit records and encrypted local SQLite backup/isolated recovery.
- Automated frontend, SQLite, and isolated MySQL CI checks.

Improve and validate these features rather than rebuilding them. Browser/device acceptance, approved hosting and mail configuration, external SMS, and production recovery validation remain outstanding. Isolated MySQL CI success is not proof of production restoration or deployment readiness.

See [the existing improvement plan](IMPROVEMENT-PLAN.md), [implemented operations and access rules](backend/OPERATIONS.md), and [verification evidence](../frontend/QA.md).

## 2. Team responsibilities

These are project-development roles, not application permission roles. Team membership must not automatically grant access to private donor or clinical records.

| Member | Recommended role | Main responsibilities | Concrete deliverables |
| --- | --- | --- | --- |
| Zie | Database, Machine Learning & Test Lead | Improve data consistency; prepare historical datasets; develop and evaluate forecasting; maintain database tests; coordinate testing. | Updated ERD/data dictionary, reproducible dataset preparation, model comparison, evaluation report, test results. |
| Cindy | Backend & Integration Developer | Maintain Laravel APIs, permissions, validation, audit history, scheduled jobs, and integration of forecast results. Implement approved operational changes. | Documented endpoints, backend tests, scheduled forecast processing, safe failure handling. |
| Airon | Frontend & UI/UX Developer | Improve existing pages, connect forms to APIs, fix mobile layouts, and build clear charts and forecast screens. | Responsive interfaces, loading/error states, accessible forms, forecast dashboard. |
| Erich | Systems Analyst & Technical Documentation Lead | Document requirements, workflows, acceptance criteria, architecture, API behavior, and ML methodology. Check implementation against agreed requirements. | Requirements document, workflow and architecture diagrams, requirements-to-test checklist, technical report. |
| Kyla | User Documentation, Training & Acceptance Testing Lead | Write illustrated instructions, prepare training/demo materials, execute user scenarios, collect usability feedback, and verify fixes. | User manual, quick-start guide, tutorial/demo, usability findings, acceptance-test report. |

### Workload and review arrangements

- Erich explains what the system must do and how it works technically.
- Kyla explains how people use it and checks whether the documented steps actually work.
- Zie should not be the only person testing Zie’s database and ML work. Kyla can execute acceptance scenarios; Cindy and Airon can review integration behavior.
- Cindy and Zie agree on database/API contracts before Airon connects the interface.
- Each member maintains documentation and tests for their contribution. Erich and Kyla coordinate consistency rather than writing everything alone.
- Use focused Git branches, reviewable changes, and passing CI before integration. Keep datasets containing private records, credentials, and database copies out of Git.
- Confirm that the professor accepts specialized roles if individual coding contributions are required.

## 3. System improvement backlog

These are proposed enhancements or acceptance work, not a list of missing implementations.

| Area | Suggested improvement | Priority / owner |
| --- | --- | --- |
| Data consistency | Replace inconsistent free-text component/location entries with approved managed lists. Preserve existing records through reviewed mappings. | High — Zie + Cindy |
| Data quality | Add a restricted review queue for missing source links, inconsistent dates, incomplete records, and possible duplicates. Never automatically merge donors. | High — Zie + Cindy |
| Donation traceability | Make donor → donation → blood-unit history easier to follow. Define an approved reconciliation procedure for incorrect source links. | High — Cindy + Airon |
| Inventory interface | Clearly distinguish available, pending, quarantined, spoiled, expired, released, and discarded stock. Improve expiry filters and explain exclusion from available stock. | High — Airon |
| Donor workflow | Improve search, long-record layouts, donation-count explanations, assignment visibility, and correction/conflict messages. | High — Airon + Cindy |
| Clinical workflow | Improve approved catalog configuration, independent-review indicators, and correction history. Keep results restricted and staff interpretations explicit. | High — Cindy + Erich |
| Alerts | Improve acknowledgement, resolution history, recipient configuration, and scheduler-health visibility. Keep current-stock alerts independent of ML. | High — Cindy + Airon |
| Reports | Add clearly defined usage, wastage, and expiry trends. Distinguish released units from discarded units and explain each calculation. | High — Zie + Cindy + Airon |
| Public availability | Test stale/withdrawn states, timestamps, mobile layouts, and the distinction between published stock and guaranteed availability. | High — Airon + Kyla |
| Account security | Review permissions with every role, test revocation/session expiry, and consider MFA for privileged accounts before deployment. | Before deployment — Cindy |
| Recovery and operations | Select approved hosting, test production MySQL restoration, protect recovery keys, configure monitoring/scheduled jobs, and rehearse rollback. | Before deployment — Cindy + Zie |
| Mail and SMS | Configure approved providers, delivery status, bounded retries, and failure reporting. Real recovery email and SMS remain pending integrations. | After provider approval — Cindy |
| Accessibility and usability | Test keyboard navigation, screen-reader feedback, zoom, touch targets, small screens, and slow connections. Record observed results. | High — Airon + Kyla |
| Training and maintenance | Keep manuals aligned with actual screens; document support ownership, known limitations, and recovery procedures. | Continuous — Erich + Kyla |

## 4. Recommended first ML feature

### Recorded blood-unit release forecasting

Proposed question:

> Based on previous recorded releases, how many units might this location release during the next seven days?

Seven days is a suggested starting horizon, not an approved operational rule. Start with a scope that has enough history, possibly one location and component, before separating every blood type and location.

Recorded releases represent fulfilled usage, not all demand and not necessarily confirmed transfusions. To claim demand forecasting later, first establish an approved request workflow that records requested, fulfilled, cancelled, and unfulfilled quantities.

### Dataset preparation

Use approved aggregates such as:

| Field | Purpose |
| --- | --- |
| Date | Establish the time sequence and reporting period. |
| Location | Identify the operational scope. |
| Blood type and component | Define the stock group when enough history exists. |
| Recorded released-unit count | Define the forecasting target. |
| Historical lag/rolling features | Summarize information available before the forecast date. |
| Missing-data and stockout indicators | Distinguish incomplete recording or constrained supply from ordinary low usage. |

Document the data source, permission to use it, coverage dates, corrections, missing periods, stockouts, and changes in recording practices. Do not assume that a missing day means zero releases.

Donor names, contact details, and clinical results are unnecessary for this target. Dataset access and exports still require authorization. Use fictional data for demonstrations unless real data use has been approved.

### Modeling and evaluation

1. Establish whether enough suitable history exists for the chosen scope and horizon.
2. Build a simple baseline, such as a recent average or previous comparable period.
3. Compare a simple regression model and a tree-based model using historical features.
4. Train on earlier dates and evaluate on later dates. Use rolling evaluation periods where practical; avoid random past/future mixing and future-information leakage.
5. Report errors in units, compare with the baseline, and review results across different periods and stock groups. Do not present an unexplained accuracy percentage.
6. Document model version, training cutoff, dataset version, evaluation periods, limitations, and reproducible execution steps.
7. Decide whether the evidence supports integration. A more complex model should not be adopted merely because it is called ML.

The [scikit-learn forecasting example](https://scikit-learn.org/stable/auto_examples/applications/plot_time_series_lagged_features.html) explains the importance of time-aware evaluation. [TimeSeriesSplit](https://scikit-learn.org/stable/modules/generated/sklearn.model_selection.TimeSeriesSplit) provides a corresponding evaluation mechanism for appropriate time-ordered datasets.

Synthetic data can demonstrate the pipeline and interface. It cannot establish real-world forecasting performance. If historical coverage is inadequate, display an insufficient-data state and document the limitation.

## 5. Proposed ML integration

Use scheduled predictions initially so training does not run inside normal staff requests. Python tooling is proposed; package selection and dependency changes belong to a later implementation decision.

```mermaid
flowchart LR
    A[Approved aggregate history] --> B[Python training and forecast job]
    B --> C[Versioned forecast records]
    C --> D[Laravel permission checks and API]
    D --> E[Staff forecast dashboard]
```

Text equivalent: approved aggregate history → scheduled model job → saved/versioned forecasts → authenticated Laravel API → staff dashboard.
 
| Responsibility | Owner |
| --- | --- |
| Dataset preparation, model training, evaluation | Zie |
| Scheduling, forecast storage, API access, failure handling | Cindy |
| Charts, filters, forecast explanations, unavailable states | Airon |
| Methodology, architecture, assumptions, technical documentation | Erich |
| User instructions, acceptance scenarios, usability feedback | Kyla |

### Forecast screen requirements

- Show historical actual releases alongside forecasts.
- Identify forecast period, generation time, data freshness, and model version.
- Show evaluation error and a prediction range only when that range has been evaluated.
- Explain scope and limitations in plain language.
- Provide clear insufficient-data, stale, unavailable, and failed-job states.
- Keep ordinary inventory workflows working when forecasting is unavailable.
- Keep forecasts restricted to authorized staff; do not silently replace approved public snapshots.

### Later extension: projected shortage indicator

Compare forecast usage with usable stock, known expiry, and documented incoming supply. State the assumptions and distinguish confirmed incoming stock from estimates. This can initially be a calculation based on the forecast rather than a second ML model.

The result supports staff review. It must not automatically authorize release, publish availability, or change clinical decisions.

Keep expiry calculation and existing threshold alerts rule-based. Donor eligibility prediction, laboratory interpretation, and automated clinical clearance are outside this proposed student ML milestone. Clear responsibilities, evaluation, and human oversight follow the principles in [NIST’s AI Risk Management Framework](https://airc.nist.gov/airmf-resources/airmf/5-sec-core/).

## 6. Suggested delivery sequence

| Stage | Work | Completion evidence |
| --- | --- | --- |
| 1. Confirm scope and data | Zie, Cindy, and Erich define the target, horizon, dataset permission, historical coverage, and exclusions. | Agreed ML question and data-readiness checklist. |
| 2. Improve data and workflows | Zie, Cindy, and Airon address prioritized quality and usability gaps. | Reviewed mappings, validated workflows, relevant passing tests. |
| 3. Develop forecasting prototype | Zie prepares reproducible data/model runs and compares against the baseline. | Evaluation on later unseen dates, documented errors and limitations. |
| 4. Integrate forecasts | Cindy and Airon connect saved results to the staff workspace. | Permission-tested API, scheduled job, usable dashboard, failure/fallback checks. |
| 5. Complete acceptance and training | Kyla and Erich coordinate independent scenarios, manuals, diagrams, and the demonstration. | Recorded acceptance results and documentation matching the implemented system. |
| 6. Validate deployment | Complete approved hosting/mail configuration, production recovery testing, and operational checks. | Observed deployment and restoration evidence; no assumed production readiness. |

### Planning checklist

- [ ] Confirm each member’s responsibilities and review partner.
- [ ] Confirm the professor’s expected ML contribution and individual deliverables.
- [ ] Select one initial forecasting target and horizon.
- [ ] Identify an approved dataset and assess its suitability.
- [ ] Define evaluation metrics and baseline before model selection.
- [ ] Prioritize the system backlog into small, reviewable tasks.
- [ ] Complete browser/device and accessibility acceptance checks.
- [ ] Keep the independent fictional demo working.
- [ ] Update requirements, API contracts, tests, and user instructions with each delivered feature.
- [ ] Keep unapproved external services and production deployment pending.

## 7. Suggested system names

These are working suggestions; availability and uniqueness have not been verified.

| Name | Suggested formal project title |
| --- | --- |
| HemoTrack | HemoTrack: A Blood Inventory and Donor Monitoring System with Machine Learning-Based Usage Forecasting |
| DugoLink | DugoLink: A Blood Repository and Donor Monitoring System with Predictive Inventory Planning |
| BloodFlow | BloodFlow: A Blood Inventory Management System with Machine Learning-Based Usage Forecasting |
| HemoPlan | HemoPlan: A Blood Repository Monitoring and Inventory Forecasting System |
| DugoWatch | DugoWatch: A Blood Inventory, Donor Monitoring, and Forecasting System |

Recommended formal title:

> HemoTrack: A Blood Inventory and Donor Monitoring System with Machine Learning-Based Usage Forecasting

DugoLink is an alternative if the team prefers a locally recognizable name. The ML wording describes proposed scope until the model and integration are implemented and evaluated.

### Rename checklist after a name is selected

- [ ] Confirm the name with the team, professor, and relevant stakeholders.
- [ ] Check suitability and potential naming conflicts before public use.
- [ ] Update interface branding, browser titles, and relevant metadata consistently.
- [ ] Update README files, manuals, diagrams, reports, and presentation materials.
- [ ] Preserve historical records, audit references, and existing data identifiers.
- [ ] Review repository/package names and URLs separately; changing a display name does not require changing every technical identifier.
- [ ] Verify navigation, assets, documentation links, and automated tests after renaming.

## 8. Related project documents

- [Existing improvement plan](IMPROVEMENT-PLAN.md)
- [Implemented operational contracts and access matrix](backend/OPERATIONS.md)
- [Connected improvements walkthrough](../frontend/IMPROVEMENTS.md)
- [Local testing guide](../frontend/TESTING.md)
- [Recorded verification evidence](../frontend/QA.md)
- [Project setup and Git workflow](../README.md)
