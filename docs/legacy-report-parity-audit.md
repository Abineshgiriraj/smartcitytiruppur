# Legacy report parity audit

Evidence: the supplied legacy Periodical Report screenshot and PGP view `pgp/resources/views/content/periodicalreport/list.blade.php` agree on the exact 17 headings. The PGP view contains hard-coded sample data, not a verified calculation. The legacy authenticated ASP.NET report pages could not be read. Do not claim full parity or copy sample counts.

Implemented: Periodical Report uses current pending complaints registered on or before the selected end date. Opening = pending before start; During this week = pending within selected dates; Total Pending = both. Age at generation (0–29, 30–59, 60–90, 91+). These are explicit interim definitions; historical opening balance and old portal date/boundary semantics need confirmation. Nine legacy department headings are retained; unmatched current departments are not silently merged or excluded: counts are included in totals and disclosed per zone in the note (including CSV). Zero zones are included within existing role scope. Actual zone/department master names must be verified locally. Same data for screen, CSV, print. No additional serial column in periodical print. Zone-source grouped layout remains print-only per previous request.

Other report references (PGP, not verified old ASP.NET):
- Department wise: S.No, Department, Pending, Resolved, Total (departmentcomplaint/print.blade.php).
- Zonal wise category: Zone, Department, Received, Resolved, Pending (zonalcategoryreport/list.blade.php; sample data).
- Ward wise: Ward, Department, Pending, Resolved, Total, Status (wardwisereport/list.blade.php; Status is details action).
- Employee wise grievance: Name, Designation, Zone, Ward, Department, Total, Pending, Completed (employeewisereport/list.blade.php).
- Escalation report PGP print: S.No, Staff Name, Mobile No, Pending Count, Completed Count. Not equivalent to current escalation event report without validation.
- Department-category, rating, department performance, employee performance: exact legacy formats unverified.
- Zone-source: preserve previously approved print layout until verified against legacy.

Next: collect legacy screenshots or printed reports with headers, totals, filters and one example drilldown for each report. Compare exact semantics, statuses, age boundaries, attribution, zero rows, permissions and sums. Do not change other report queries solely on the PGP examples. Run php -l for changed files, php tests/test_periodical_report.php, inspect local data, verify printed/CSV outputs. No migration or live deployment.
