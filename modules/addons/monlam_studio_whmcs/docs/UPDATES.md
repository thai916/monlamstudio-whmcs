# One-click updates

*Addons ▸ Monlam Studio WHMCS ▸ Updates* installs the newest release from the GitHub repository `thai916/monlamstudio-whmcs`. The first version with this tab (0.6.0) still has to be uploaded by hand.

## Set up once
1. **Token** (only while the repository is private): on GitHub create a *fine-grained personal access token*, resource owner `thai916`, *Only select repositories* ▸ `monlamstudio-whmcs`, *Repository permissions* ▸ *Contents: Read-only*. Paste it into the Updates tab and press *Save*. It is stored encrypted and never shown again. When it expires, the tab says so; save a new one there.
2. If the tab shows "One-click updates are not possible here", follow the reason it gives (usually folder permissions).

Only administrators with WHMCS's built-in *Full Administrator* role and the permission *Configure Addon Modules* can check, install or change the token.

## Publish a release
1. Raise `MONLAM_STUDIO_VERSION` in `core/bootstrap.php` and `features/quick_pay/lib/bootstrap.php`, add the CHANGELOG entry, merge to `main`, and run `php tools/build.php`.
2. On GitHub: *Releases ▸ Draft a new release*. Tag `v` + version, for example `v0.6.1`, created on `main`. Write the notes; WHMCS shows them before updating.
3. Attach **one** file: `monlam_studio_whmcs<version>.zip` from the build. GitHub's own "Source code" files are ignored.
4. Leave **Set as a pre-release** unticked and *Set as the latest release* ticked, then *Publish release*. Drafts and pre-releases are never offered.

WHMCS looks once a day with its cron; *Check now* looks at once.

## What "Update now" does
1. Downloads the attached ZIP and compares it with the SHA-256 checksum GitHub recorded at upload.
2. Refuses it if it contains anything outside this addon's two folders, lacks a needed file, carries another version than its tag, or has PHP code this server's PHP cannot parse.
3. Saves the current version as a ZIP in `modules/addons/monlam_studio_whmcs_backups/` (the newest three are kept).
4. Swaps the whole folder `monlam_studio_whmcs`. In the old folder `monlam_whmcssuite` (forwards payment links already sent and the Razorpay webhook) it only overwrites files that changed and removes nothing.
5. Opens the page again, which makes WHMCS run the addon's upgrade step.

Up to step 4 nothing in use is touched. If the swap fails, the previous version is put back. Settings and data are in the database and are not part of an update. Files you changed or added yourself inside `monlam_studio_whmcs` are only in the backup afterwards.

## Go back to the previous version
In cPanel's File Manager, copy the newest ZIP from `modules/addons/monlam_studio_whmcs_backups/` to the WHMCS folder (the one with `configuration.php`), extract it there and delete the copy. The database is not rolled back.

## Security
Whoever can publish a release in the repository can run code on the billing server. Keep two-factor login on for the GitHub account and give nobody else write access. The checksum protects against damaged downloads, not against someone who controls that account.
