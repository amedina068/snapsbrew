# Editor browser tests

Run `npm run test:editor-v2-save` to check the message that the editor shows
when the API refuses a save with 409. The runner reads `EDITOR_BASE_URL`, or the
worktree's `APP_URL`, and creates an idempotent
`editor-browser-smoke@example.test` fixture in that environment only. The
fixture adds a template with a v2 editor document for this test. The API reads
the session cookie only from a stateful domain, so serve the app on `localhost`
or set `SANCTUM_STATEFUL_DOMAINS` to the host and port of `EDITOR_BASE_URL`.

The browser sandbox remains enabled by default. A trusted local root container
can opt in to Chromium's `--no-sandbox` flag with `EDITOR_BROWSER_NO_SANDBOX=1`.

`npm run test:editor` is a Playwright spec. See `tests/e2e/README.md`.
