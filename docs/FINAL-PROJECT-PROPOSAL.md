# Final Project Proposal

## Davao del Sur Blood Repository and Donor Monitoring System

- **Project extension** · Machine Learning for Recorded Blood Unit Release Forecasting
- **Subject** · Application Development & Emerging Technologies
- **Team** · Zie, Cindy, Airon, Erich, and Kyla
- **Date** · 2 December 2026

### Project overview

We propose to complete and evaluate a web application for managing authorized donor records, tracing donations to blood units, monitoring inventory, and publishing approved stock summaries. The project adds a machine learning feature that estimates recorded unit releases over seven days. Staff can use the estimate alongside recorded stock and expiry information when planning inventory.

Staff need to trace a unit to its source, review changes, and see which units are available or nearing expiry. Public visitors need a clear way to check what the facility has published. The project brings those tasks into one system with separate public and staff access. During acceptance testing, the team will ask authorized reviewers to assess whether the workflows and reports support these tasks.

### Objectives

1. Maintain donor, donation, and inventory records with permissions for each staff role and an audit trail for sensitive changes.
2. Provide expiry monitoring, stock alerts, reports, and a public page for approved availability snapshots.
3. Build a seven-day recorded-release forecast for one blood type, component, and storage location.
4. Evaluate the model on later historical periods and compare its error with a recent-average baseline.
5. Deliver a reproducible setup, API guide, user instructions, and acceptance test evidence.

### Scope and architecture

The system serves a public home and availability page alongside an authenticated staff workspace. Staff capabilities include assigned donor records, donation and unit history, inventory updates, review of restricted clinical records, reports, and stock alert acknowledgement. Account administration, audit review, and local SQLite recovery each require their own permissions. Public visitors see approved aggregate availability with publication timestamps.

A responsive HTML, CSS, and JavaScript frontend calls Laravel JSON endpoints under `/api/v1`. Laravel enforces session authentication, CSRF checks, permissions, validation, and transaction boundaries. SQLite supports local development and isolated testing. MySQL is the target database for deployment. Deployment and notification delivery depend on approval and service configuration.

### Machine learning methodology

The target is the daily count of recorded blood-unit releases within the selected stock group. The count measures fulfilled usage. Unfilled requests and transfusions require separate records before the team can evaluate forecasts of those outcomes. Training uses aggregate daily counts and calendar dates. A verified recording period establishes which days can be counted as zero.

The offline training command fits weekday effects with L2 regularization and compares them with a 28-day mean baseline. Each evaluation uses earlier data to predict the following seven days. The team compares mean absolute error in units across three consecutive evaluation weeks. The command selects the method with lower error, uses the baseline on ties, and saves the forecast with its scope, date range, generation time, and evaluation results. For a pilot, the team will additionally assess prospectively collected releases after each forecast is issued. [Ridge regression](https://scikit-learn.org/stable/modules/generated/sklearn.linear_model.Ridge.html) · [Time-aware forecast evaluation](https://scikit-learn.org/stable/auto_examples/applications/plot_time_series_lagged_features.html)

The implementation requires 84 to 365 verified days and releases on at least seven days for the selected stock group. No historical dataset is currently available. Isolated test records can verify model behavior and integration. Operational accuracy requires approved data and later evaluation. Forecasts are advisory. Authorized staff retain responsibility for stock release and clinical decisions.

### Evaluation and deliverables

| Area | Acceptance evidence |
| --- | --- |
| Correctness | A fictional record moves through registration, assignment, donation, unit linkage, inventory, and reporting with traceable changes. |
| Access and privacy | Role tests verify record access, denied API requests, and the separation of public counts from staff data. |
| Usability | Reviewers complete common tasks on desktop and mobile, including keyboard navigation and recovery from errors. |
| Forecasting | Tests cover missing history, time boundaries, model selection, and stale results. Once approved records exist, report forecast and baseline errors in units. |
| Reproducibility | Setup guide, API documentation, automated tests, Git history, and a short operating tutorial accompany the system. |

### Team responsibilities and proposed schedule

| Member | Responsibility |
| --- | --- |
| Zie | Database quality, ML evaluation, and test coordination |
| Cindy | Laravel APIs, permissions, and forecast integration |
| Airon | Frontend, responsive layouts, and forecast presentation |
| Erich | Requirements, architecture, and technical documentation |
| Kyla | User guide, training, and acceptance testing |

| Stage | Work |
| --- | --- |
| Week 1 | Confirm workflow requirements and verify the connected system. |
| Week 2 | Complete integration tests and review public and staff screens. |
| Week 3 | Verify the forecasting pipeline and document the data required for an operational pilot. |
| Week 4 | Run team acceptance tests, address defects, and prepare the presentation and handover. |

### Expected outcome

The team will deliver an inventory and donor monitoring application that demonstrates traceable records, role-based access, public stock publication, and a reproducible forecasting workflow. Staff can review estimates after the project has sufficient verified release history. The final presentation will report implemented features, observed test results, and the evidence needed for a pilot.
