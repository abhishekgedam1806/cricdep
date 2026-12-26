# Firebase authentication and Firestore

## Firebase project

- Project: `planning-with-ai-505ef`
- Web app ID: `1:890903521748:web:7f1bfaf953463347894e41`
- Web configuration: `app/firebase-config.json` (Firebase web API keys are public client configuration, not server secrets)
- Providers deployed: Email/password, Google, anonymous (existing provider preserved)
- Firestore database: `(default)`, `nam5`
- Firestore rules: `firestore.rules`

The app loads the modular Firebase JavaScript SDK from Google's CDN in `app/firebase-auth.js`. Firebase Auth handles email/password, Google popup sign-in, phone OTP, email verification, and password reset. Auth state is persisted by Firebase in the browser.

## Existing app data and sessions

Firebase Auth is the identity provider. `app/auth.php?action=firebase_session` verifies the Firebase ID token with Firebase Identity Toolkit and maps the Firebase UID to the existing MySQL `users` row using `auth_firebase`. This keeps current CricketDep match, tournament, team, and player data in MySQL while restoring the existing PHP session after Firebase sign-in.

Existing PHP email/password accounts retain a compatibility sign-in path. After a successful legacy password check, the app attempts to create and map a Firebase email account. A failed migration does not discard the validated PHP session. Existing Google and phone identities can map to a MySQL user by verified email or verified Indian mobile. If email and mobile point at separate MySQL users, the bridge rejects automatic linking and asks the user to contact support.

Firestore stores a private profile at `users_private/{uid}` and a minimal signed-in-readable profile at `users_public/{uid}`. Firestore rules prevent users from reading another user's private profile and reject writes to all unspecified paths. Admin and super-admin privileges remain server-managed in MySQL and are never accepted from Firestore.

## Phone Authentication production setup

Phone-to-email linking and phone login on production domains use Firebase Phone Auth and reCAPTCHA. Localhost and ngrok keep the existing demo OTP (`123456`) while testing, so those test sessions do not need Firebase billing. Demo verification is limited to the pending mobile in the current PHP session and expires after 10 minutes. Do not use this demo OTP on a production domain. Firebase CLI provider deployment supports anonymous, email/password, and Google sign-in. Enable Phone in Firebase Console under Authentication, then link a Cloud Billing account before sending production SMS. Set SMS region policy to India if the app remains India-only. Use Firebase's fictional phone numbers for development tests after enabling the provider.

The mobile OTP screen also offers WhatsApp. On localhost and ngrok, this option intentionally uses the same session-bound demo code (`123456`). On production, WhatsApp OTP is sent by the PHP auth endpoint through Meta's WhatsApp Cloud API and signs in through the existing PHP/MySQL session bridge. Firebase email/password, Google, and SMS sign-in remain unchanged. WhatsApp OTP requires a Meta-approved authentication template with a copy-code OTP button and these server environment variables:

- `CRIC_WABA_ACCESS_TOKEN`
- `CRIC_WABA_PHONE_NUMBER_ID`
- `CRIC_WABA_OTP_TEMPLATE_NAME`
- `CRIC_WABA_OTP_LANGUAGE` (defaults to `en_US`)
- `CRIC_WABA_GRAPH_VERSION` (defaults to `v27.0`)
- `CRIC_WABA_OTP_TTL_SECONDS` (defaults to `300`, set it to match the template expiration)

Keep these values in the web server environment only. Never place the access token in HTML, JavaScript, Firestore, or a committed config file. The Help Center's WhatsApp contact stays controlled separately through the admin support settings.

`localhost` is already an authorized domain. For an ngrok or production address, add its hostname in Firebase Console under Authentication settings. Keep the Google OAuth redirect URI list in `firebase.json` aligned with the Firebase Auth handler and your app domain before deploying again.

## Google OAuth branding

Google provider configuration is in `firebase.json` and was deployed to Firebase. The current OAuth support email is the Firebase CLI account email used during setup. Replace it with CricketDep's official support email before public launch if a different contact should be shown to users.

## PHP requirements

The server requires the existing PHP MySQL connection, cURL, OpenSSL, PDO MySQL, and mbstring. `app/auth.php` calls Firebase Identity Toolkit over HTTPS to verify ID tokens. Admin demo sign-in on localhost uses mobile `8888888888` or `7777777777` with demo code `1234`, and only succeeds when that mobile is already attached to an active admin account. Fixed demo admin credentials are disabled on ngrok and production. Remote admin sign-in uses email/password or Google followed by MFA. Production admin MFA uses Twilio Verify and needs `CRIC_TWILIO_ACCOUNT_SID`, `CRIC_TWILIO_AUTH_TOKEN`, and `CRIC_TWILIO_VERIFY_SERVICE_SID`. The older PHP Google OAuth and mail endpoints remain for compatibility but are no longer the primary login UI.

## Deploy

Use the default Firebase project pinned in `.firebaserc`:

```powershell
npx -y firebase-tools@latest deploy --only auth,firestore:rules
```

Only Firebase Authentication provider configuration and Firestore rules are included in that deploy. It does not publish the PHP website. Review rules in `firestore.rules` before extending Firestore data access.
