# Employee submission source metadata

Apply database/migrations/2026_12_submission_source_detail.sql to the intended backed-up database first. Public and detail-free registrations remain backward compatible; a staff submission with a detail rolls back if the column is missing.

Existing Super Admin, Admin and Call Centre intake role gate is retained. Both fields are optional; blank source defaults to Website. Anonymous and unauthorized POST source/detail values are ignored. Staff complaint details display the source and detail, while public shared complaint views omit both. Existing report aggregations use the stored source and include new values dynamically. Excel detail export is limited to Super Admin, Admin and Call Centre. Old source values remain untouched. Tamil public-form translation added; existing Hindi/Malayalam fallback stays unchanged for new labels.

Local checks: run PHP lint, tests/test_complaint_submission_source.php, preview all five dynamic detail fields, switch source and reset, register with blank values, verify database values and complaint details, check anonymous spoof rejection, and verify report export permissions. No routing, OTP, CAPTCHA or existing complaint rows are changed by this code.
