# Fluency Builder v2

This is the parallel-release version of Reading Fluency Builder. The original
application remains at `/fluencybuilder`; v2 is served at `/fluencybuilder/v2`.
It keeps PHP templates, plain JavaScript, CSS, MySQL, shared BYU authentication,
and the shared ELC UI. It does not use jQuery.

## Install and configure

1. Back up the Fluency Builder database. The migrations add `fbv2_*` tables and
   do not alter the original `Users`, `Passages`, `Questions`, `Vocabulary`,
   `Scores`, or `History` tables.
2. Deploy this directory under `/fluencybuilder/v2` with HTTPS and PHP's
   `mysqli`, `mbstring`, `openssl`, and `curl` extensions. Keep the sibling
   `sharedAuth` and `shared-ui` directories available.
3. Set `APP_PRIVATE_ROOT` to the existing private configuration directory and
   optionally `FBV2_PUBLIC_BASE_URL` to the absolute HTTPS v2 URL.
4. Run `php v2/migrations/apply.php` once per environment. Its migration ledger
   makes later runs safe. Run `php v2/tests/smoke.php` against a local test
   database user with permission to create and drop a disposable database.
5. Sign in as an existing Fluency Builder editor. That user is a v2 admin and
   can approve teachers in **Admin**. Approved teachers can create local courses;
   Canvas instructor launches can create or manage their linked courses.
   While creating an assignment, teachers can open the passage editor, add a
   quiz and vocabulary list, review reading chunks, and return with the new
   passage selected. The assignment draft is retained in that browser tab.
6. Configure AI keys in the private server environment only:
   `FBV2_OPENROUTER_API_KEY`, `FBV2_OPENAI_API_KEY`, and optionally
   `FBV2_OPENROUTER_FREE_MODEL` or `FBV2_OPENAI_MODEL`. OpenRouter generation
   checks that the selected model is free. OpenAI use has a $10/month cap from
   `fbv2_settings`; local chunking works without either key. Generated chunks
   are cached by text version.
7. Follow [Canvas setup](lti/README.md) in a staging course, including the
   signed Login ID custom claim, roster scope, grade scope, signing key, and
   a real enrolled student gradebook test. Schedule grade retries via
   `php v2/lti/retry-grades.php`.

## Parallel term and cutover

Both versions can be used during the parallel term. V2 reads the original
passage library and shows original `History` entries on its dashboard. V2
assignments, attempts, and grades use only v2 records. The original app keeps
its existing score display. Editing an original library passage creates a new
v2 snapshot on its next selection; an existing assignment keeps its saved
version. Teacher passages are plain text and private until shared with a named
teacher. Student-pasted passages are private and never appear in course reports.

After a full term, back up the database, verify Canvas grades and reports,
then redirect the main app entry point to v2. Keep the original app available
for its historical records until archival is complete. Do not remove the
original tables as part of this release.

## Verification

The disposable database smoke test covers course enrollment, immutable
assignment content, timed WPM, server-scored quiz retries, grade calculation,
personal-text privacy, and exact chunk coverage. PHP and JavaScript syntax
checks should run for every release. Before live teaching, verify keyboard
reader controls, mobile layout, Canvas iframe launch in Chrome and Safari,
roster visibility for students who have not launched, and actual gradebook
passback in the BYU Canvas staging course.
