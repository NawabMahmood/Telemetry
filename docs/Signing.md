# Signing the desktop app

Signing removes the "unidentified developer" (Mac) and "Windows protected your PC" (Windows)
warnings. It cannot be done without accounts in your own name, because the signature is a
statement of who published the app. Once the accounts exist, the workflow in
`.github/workflows/desktop-release.yml` builds, signs and uploads the apps on GitHub's own
Mac and Windows machines.

That workflow has not been run yet. Expect to adjust it on the first run.

## Mac

1. Join the Apple Developer Program (a yearly fee) at developer.apple.com/programs.
2. In Certificates, Identifiers & Profiles, create a **Developer ID Application** certificate,
   download it, open it in Keychain Access and export it with its private key as a `.p12` file
   with a password.
3. At appleid.apple.com, create an **app-specific password** (used to notarize).
4. Add these repository secrets (Settings > Secrets and variables > Actions):

| Secret | Value |
|---|---|
| `MAC_CERT_P12` | The `.p12` file, base64-encoded (`base64 -i cert.p12 | pbcopy`) |
| `MAC_CERT_PASSWORD` | The password you set on the `.p12` |
| `APPLE_TEAM_ID` | Your 10-character Team ID (Membership page) |
| `APPLE_ID` | The Apple ID email of the developer account |
| `APPLE_APP_PASSWORD` | The app-specific password from step 3 |

The build signs every program inside the app, including the bundled PHP, with the hardened
runtime, then sends it to Apple to be notarized and staples the result.

## Windows

Microsoft's own service is the simplest route for an individual in the USA or Canada:
Azure Artifact Signing (formerly Trusted Signing). It needs a paid Azure subscription and an
identity check, and is billed monthly. Elsewhere, or as an alternative, buy an OV code-signing
certificate from a certificate authority; those now come on a hardware key or a cloud signing
service, and the Sign step in the workflow would be replaced with that provider's tool.

1. In the Azure portal, create an Artifact Signing account, complete identity validation, and
   create a **Public Trust** certificate profile.
2. Create an app registration (service principal), give it the *Artifact Signing Certificate
   Profile Signer* role on the account, and create a client secret.
3. Add these repository secrets:

| Secret | Value |
|---|---|
| `AZURE_TENANT_ID`, `AZURE_CLIENT_ID`, `AZURE_CLIENT_SECRET` | From the app registration |
| `AZURE_SIGNING_ENDPOINT` | The account's endpoint, for example `https://eus.codesigning.azure.net/` |
| `AZURE_SIGNING_ACCOUNT` | The Artifact Signing account name |
| `AZURE_CERT_PROFILE` | The certificate profile name |

A newly signed Windows app can still show a SmartScreen notice until enough people have run
it; the notice then names you as the publisher instead of "Unknown publisher".

## Running it

The Windows build also makes `Telemetry-Setup.exe`, a single signed installer (built with Inno Setup
from `desktop/build/installer.iss`). That is the file to give people.

Actions tab > Desktop release > Run workflow. The signed zips appear as artifacts of the run.
Pushing a tag such as `v10.7.0` also attaches them to a GitHub release.

A build whose secrets are missing is still produced, unsigned, so you can set up one
platform at a time.
