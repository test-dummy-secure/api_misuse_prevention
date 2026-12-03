# Reporting Design

Reports are generated from saved project, discovery, assessment and finding records. JSON exports include project and gateway information, API inventory, assessment history, findings, severity distribution, coverage and limitations. CSV currently exports finding rows.

Coverage counts only completed applicable checks (`Passed` and `Failed`) over recorded applicable results. Blocked, inconclusive, pending and untested checks do not count as passed. A report without an assessment has zero assessment coverage rather than an inferred security rating.

JSON and CSV are implemented. PDF, Excel and assessment-to-assessment comparison are not implemented yet.
