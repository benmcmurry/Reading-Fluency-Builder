# Fluency Builder v2 Canvas LTI setup

Register an LTI 1.3 Developer Key in the BYU Canvas test environment first.
Configure the same environment for every URL and value below; use separate
credentials and keys in production.

## Server configuration

Set these values in the server's private environment, outside the web root:

| Variable | Value |
| --- | --- |
| `FBV2_LTI_ISSUER` | Canvas issuer (`https://canvas.instructure.com` for hosted production Canvas) |
| `FBV2_LTI_CLIENT_ID` | LTI Developer Key client ID |
| `FBV2_LTI_DEPLOYMENT_ID` | Installed tool deployment ID |
| `FBV2_LTI_AUTH_URL` | Canvas OIDC authorization URL; for hosted production Canvas Platform Storage, use `https://sso.canvaslms.com/api/lti/authorize_redirect` |
| `FBV2_LTI_TOKEN_URL` | Canvas LTI service token URL |
| `FBV2_LTI_JWKS_URL` | Canvas public signing key URL |
| `FBV2_LTI_PRIVATE_KEY_PATH` | Absolute path to the tool's PEM RSA private key |
| `FBV2_LTI_KEY_ID` | `kid` for the public JWK |
| `FBV2_LTI_WORKER_SECRET` | Optional secret for HTTP grade-retry worker |

Keep the private key and worker secret out of Git and application logs. The
`/lti/jwks.php` endpoint publishes only the corresponding public key.

## Canvas Developer Key

- OIDC login URL: `https://YOUR_HOST/fluencybuilder/v2/lti/login.php`
- Target/redirect URL: `https://YOUR_HOST/fluencybuilder/v2/lti/launch.php`
- Public JWKS URL: `https://YOUR_HOST/fluencybuilder/v2/lti/jwks.php`
- Enable `assignment_selection` with `LtiDeepLinkingRequest`, targeting the
  same `launch.php` URL. Enable course navigation if desired, also targeting
  `launch.php`.
- Grant LTI Advantage scopes `https://purl.imsglobal.org/spec/lti-ags/scope/score`
  and `https://purl.imsglobal.org/spec/lti-nrps/scope/contextmembership.readonly`.
- Set tool privacy to Public, then configure the signed custom field
  `fluencybuilder_netid` using the verified Canvas **Login ID** substitution
  for the BYU installation. Test that it is the user's BYU NetID before
  enabling enrollment. Do not use email prefix or SIS ID as a substitute.
- Optionally set `com_instructure_assignment_id=$Canvas.assignment.id` for
  diagnostics. The tool does not need a separate Canvas REST API key.

Teachers first launch Fluency Builder in a Canvas course and connect it to a
new or existing local course. They create a bundle in Fluency Builder, then
select it in Canvas's External Tool assignment picker. Set Canvas points and
due dates in Canvas. A completed bundle sends a percentage through AGS.

The roster refreshes on a teacher launch when its last successful sync is more
than one hour old. Teachers can also POST `course_id` and `csrf` to
`/lti/sync-roster.php`; obtain the token with `fbv2_lti_csrf()`. To retry failed
grade deliveries, run `php v2/lti/retry-grades.php` on a schedule or POST to
the endpoint with `Authorization: Bearer <FBV2_LTI_WORKER_SECRET>`.

Canvas launches with `lti_storage_target` store a one-time browser proof through
`lti.put_data` and retrieve it through `lti.get_data` before the server accepts
the signed launch. The postMessages use the configured OIDC authorization
origin and validate the response origin, source frame, message ID, and key.
When Platform Storage is not available, a short-lived Secure, HttpOnly,
SameSite=None, Partitioned cookie binds the browser instead. A missing or
mismatched proof blocks the launch; the database state is also single-use.
The browser handoff requires JavaScript. Canvas mobile apps do not currently
support these postMessages, so test their cookie behavior separately.

After a complete successful Canvas roster fetch, students and teachers who
were enrolled *through Canvas* and are no longer on the active roster lose
course access. Local owner and local co-teacher memberships remain intact.

Before production use, test with an enrolled staging student, not Canvas
Student View. Verify the roster, assignment launch, gradebook entry, retry
status, a dropped student's access, and embedded browser sessions in Chrome
and Safari. Also verify a state initiated in one browser is rejected in a
second browser. Platform Storage binds the OIDC launch; browsers that block
all embedded session cookies may still need a top-level launch for subsequent
pages.
