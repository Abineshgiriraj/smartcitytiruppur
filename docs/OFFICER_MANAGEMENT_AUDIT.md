# Officer management audit and local verification

Operational master and mapping lists now default to named active officers. Historical officers remain available in the directory using the inactive/all filter; unnamed records display their ID. No migration or data cleanup is performed.

Mapping saves validate active officer, department/category consistency and active ward/zone, add the implied department when a category is chosen, and commit all mappings together. The form only adds responsibilities; removal, reassignment and changes to existing duties require separate reviewed workflows. Mapping changes can affect future routing: confirm official responsibilities before saving. Officer creation requires a designation; linked accounts must be active personal officer logins and not already associated with an officer. Direct officer status toggles in masters are blocked.

Mapping Details uses the current routing authorization and candidate functions rather than requiring an additional approval row for each mapped candidate. It still does not certify an officer's real-world authority or guarantee a successful transfer (handover also checks active personal login and complaint history).

Local verification: lint all changed PHP files. Verify active dropdown and table, search by ID, historical directory pagination, missing-name fallback, mismatched category/department rejection, inactive ward rejection, duplicate link rejection, and mapping details against the actual routing worker on a test database. No production changes. Existing role, user management and legacy data paths need further integration audit; do not automatically fill missing mappings or change complaint ownership based on counts alone.
