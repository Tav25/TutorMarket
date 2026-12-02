# Testing
PO screenshot (02.12.2026) confirms the previous Docker setup serves the WordPress language installer on localhost:8080. It does not confirm completed installation or persistence.

Current changes: plugin activation/schema, basic auth and profile/catalog code. Runtime tests pending. Run PHP lint on plugin source, then activate on a disposable installed WordPress site and verify five tables, repeated activation, roles, pages and registrations. Test mail via http://localhost:8025 (local Mailpit). Do not use real accounts/data. Financial and booking tests are not implemented yet.
