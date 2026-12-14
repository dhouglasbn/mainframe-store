# Mainframe on Vercel: what's in this repository and how to deploy it

This repository is the ServerlessWP starter with the **Mainframe** store copied in from the Local site (`mainframe.local`) on 2026-12-11. The ServerlessWP wiring (`api/`, `vercel.json`, its MU plugins and `wp-config.php`) is unchanged, apart from two SureCart settings added to `wp-config.php`.

## What was copied

| Part | Where | Notes |
|---|---|---|
| WordPress core 7.2 | `wp/` | Byte-identical to the starter's core, so git shows no change. |
| Plugins (12) | `wp/wp-content/plugins/` | Elementor, WooCommerce, Astra Starter Templates, SureCart, SureForms, SureMembers, SureCookie, SureRank, Spectra, Presto Player, Omnisend, Novamira. All 12 are active in the database. The starter's `sqlite-database-integration` and `tidb-compatibility` stay. |
| Theme | `wp/wp-content/themes/astra/` | Active theme. The starter's Twenty Twenty-Five stays, unused. |
| Media | `wp/wp-content/uploads/` | 62 MB: product photos, logo, Elementor and plugin files. |
| MU plugin | `wp/wp-content/mu-plugins/elementor-safe-mode.php` | Elementor's; next to the two ServerlessWP loaders. |
| Database | `database/mainframe.sql` | Full export: 76 tables, 14 MB. **Not committed** (see below). |

Left out on purpose:
- Local's `local-xdebuginfo.php`, a debug page that must not be public.
- The Apache `.htaccess`; ServerlessWP routes requests itself.
- Empty upgrade temp folders and WooCommerce's log files (`uploads/wc-logs`).

Checks run after the copy:
- A robocopy dry run found no file that differs from the Local site.
- Every one of the 27,431 copied files is visible to git; the root `.gitignore` rules are now anchored, so SureCart's own `CLAUDE.md` is no longer skipped.
- The database export was restored into a scratch database: all 76 tables match the Local site, except four cron and cache rows the running site rewrote meanwhile.
- **MariaDB:** the export loads into MariaDB 10.11 in strict mode with no errors or warnings. All 76 tables come out identical to the MySQL restore (row counts plus a fingerprint of every row). WordPress reads the MariaDB copy normally: 34 products, 14 pages, 49 media items.

## The database files are not committed

`database/*.sql` and `database/*.local.txt` are in `.gitignore`. They contain user password hashes, the customer order, form entries, and SureCart's encrypted API token. They only need to reach the live database once; Vercel never reads them from the repository.

- `database/mainframe.sql`: the exact Local database, with `http://mainframe.local` URLs.
- `database/make-live-dump.ps1` (committed): builds `database/mainframe-live.sql`, the same database with every `http://mainframe.local` URL rewritten to the live address. That covers 438 rows of plain URLs and 49 rows of Elementor's escaped `http:\/\/` form. Email addresses such as `hello@mainframe.local` stay as they are.
- `database/vercel-env.local.txt`: the environment variables to add in Vercel, including the SureCart key.

## Deploying

### 1. Create a MariaDB database
ServerlessWP's README recommends MySQL-compatible databases, not SQLite, for e-commerce; MariaDB is one. Ask your host for MariaDB 10.6 or newer, as WordPress recommends; the export was tested on 10.11. Note the host, port, database name, user and password, and check three things with your host:
- **Remote access from anywhere.** Vercel functions have no fixed IP address, so the database must accept connections from any address. Protect it with a long, unique password.
- **SSL.** This repo's `wp-config.php` connects over SSL. If the host has no SSL, set `SKIP_MYSQL_SSL=1` in step 4.
- **Location and connections.** Each page runs many queries, so pick a server close to your Vercel functions' region. Serverless traffic opens many short connections, so a plan with a very low connection limit can refuse visitors at busy moments.

### 2. Build the live database file
Run this on this computer, with the Local site started. Use your live address (the Vercel domain or your own):

```powershell
.\database\make-live-dump.ps1 -LiveUrl https://YOUR-DOMAIN -Refresh
```

- `-Refresh` re-exports the Local site first, so recent changes are included.
- MariaDB needs no `-Collation` option: it supports the tables' `utf8mb4_unicode_520_ci` collation as they are. That option exists only for hosts that don't, such as TiDB.
- The script also clears Elementor's rendered-widget cache, which held links escaped too many times for the rewrite to match. Elementor rebuilds that cache by itself.
- The script ends with a check and fails if any old URL is left.
- A few `mainframe.local` mentions are meant to stay: the demo email addresses (`hello@` and `woocommerce@mainframe.local`), one Omnisend log line, and Novamira's `novamira_ai_abilities_domain` setting, which is left as it is.
- **Already built for `https://mainframestore.vercel.app` (11 Dec 2026).** Local closed in the middle of that run, so the same steps were finished on a temporary MariaDB 10.11 server. The file's first line is a MariaDB-only instruction, so import it with the MariaDB client below, not MySQL's. It was checked by importing it into an empty MariaDB database:
  - 76 tables, with the site and home addresses on the live domain;
  - 14 pages and 34 products;
  - all 64 Elementor layouts valid.

### 3. Import it into the live database
Run this from the repository folder, with Local's MariaDB client. It asks for the password:

```powershell
& "C:\Users\Dhoug\AppData\Roaming\Local\lightning-services\mariadb-10.11.18+0\bin\win32\bin\mariadb.exe" --host=HOST --port=PORT --user=USERNAME -p --ssl --default-character-set=utf8mb4 DATABASE -e "source database/mainframe-live.sql"
```

Drop `--ssl` if your host has no SSL. The import replaces any tables of the same names in that database.

### 4. Set Vercel environment variables
Add these in the project's settings, from `database/vercel-env.local.txt`:
- `DATABASE`, `USERNAME`, `PASSWORD`, `HOST`: the MariaDB connection. `HOST` takes the form `host:port` when the port isn't 3306. With all four set, ServerlessWP uses this database instead of SQLite. Add `SKIP_MYSQL_SSL=1` only if your host has no SSL.
- `SURECART_ENCRYPTION_KEY`: must be the Local site's key, or SureCart can't read its token.
- `VERCEL_SUPPORT_LARGE_FUNCTIONS=1`: see the size note below.
- `SERVERLESSWP_STREAM_PROVIDER=vercel-blob` and `SERVERLESSWP_STREAM_VERCEL_ACCESS=private`: media uploads. See "Media uploads" below.

### 5. Push and deploy
Commit and push; Vercel deploys from the repository. Then log in with the same WordPress users and passwords as on the Local site.

## Things to know before going live

- **Size.** The whole `wp/` folder (about 590 MB) is bundled into one function. That is over Vercel's standard 250 MB function limit. Vercel's Large functions (beta, up to 5 GB) need Fluid compute with Active CPU turned on and `VERCEL_SUPPORT_LARGE_FUNCTIONS=1`. Removing plugins the store doesn't use would shrink it: SureCart 78 MB, Presto Player 16 MB, SureMembers 8 MB, Starter Templates 18 MB, Omnisend 8 MB.
- **How the function runs at this size.** The starter needed two changes, both in this repository:
  - `api/vercel.js` is a standard Node.js handler, and `vercel.json` sets `NODEJS_HELPERS=0` instead of `NODEJS_AWS_HANDLER_NAME`. Vercel's launcher for AWS-style handlers crashes about a second into each request once a function is over 250 MB (`Unexpected end of JSON input` in `/opt/rust/nodejs.js`), and every page then times out at 60 seconds. This is the same fix as Veritas Advocacy's.
  - `lib/runtime-dir.js` replaces ServerlessWP's copy of `wp/` into `/tmp`, which it makes on every cold start so WordPress can write files. Vercel's `/tmp` holds 500 MB, less than `wp/`. The replacement copies what WordPress writes to (uploads, mu-plugins and the small files) plus `wp-admin`, about 71 MB. It links `wp-includes`, plugins and themes, which are read-only on Vercel anyway.
  - `wp-admin` must stay a real copy. Admin pages find WordPress from their own folder, and PHP follows links. So when `wp-admin` was linked, every admin page ran WordPress from the read-only bundle. Media uploads then failed with "The uploaded file could not be moved to wp-content/uploads/2026/12."
  - It was written against `serverlesswp` 0.7.3, which `package-lock.json` pins. Check it still applies before upgrading that package.
- **Elementor prints its CSS inside each page.** On the live site, Elementor → Settings → Performance → CSS Print Method is set to Internal Embedding, so the styles live in the database. With the default, External File, Elementor writes `uploads/elementor/css/post-*.css` on whichever Vercel server rendered the page first. Every other server, and every new one, then links to a file it doesn't have, and pages lose their styling. Keep it on Internal Embedding.
- **Elementor's local Google Fonts.** The style files in `wp/wp-content/uploads/elementor/google-fonts/css/` load their fonts through relative links (`../fonts/…`), so they work on any domain. Elementor wrote them with `http://mainframe.local` links, so if you copy uploads from the Local site again, change those links back to relative.
- **Media uploads go to Vercel Blob.** A Vercel server's disk is temporary, and each server has its own. An image saved there is missing on the other servers and gone at the next cold start or deploy. So uploads go to a **private** Blob store connected to the `mainframe.store` project only. Don't connect it to `mainframe-store`: that project has no MySQL settings, and a store would make it start a new, empty SQLite site.
  - Two environment variables turn this on: `SERVERLESSWP_STREAM_PROVIDER=vercel-blob` and `SERVERLESSWP_STREAM_VERCEL_ACCESS=private`.
  - Vercel's sign-in token for the store reaches WordPress through the request, so no key is copied anywhere.
  - Uploaded files are served by WordPress at their usual `/wp-content/uploads/…` addresses and cached at Vercel's edge for a day.
  - Plugins, themes, mu-plugins, and `.php`/`.log` files stay local.
  - Images that came from Local stay in the deployment and aren't in the store. They display as before, but WordPress's "Edit image" tool can't open them.
  - Vercel rejects requests over 4.5 MB, so upload images below about 4 MB.
  - On the Hobby plan the store is free up to 1 GB, 10 GB of downloads and 2,000 writes a month. Each upload writes the original plus up to 8 resized copies. Going over a limit doesn't cost money, but Vercel blocks the store for 30 days, and uploaded images stop loading.
- **Cold starts.** The first request on a new Vercel server sets up WordPress before answering, so expect a slow first load after quiet periods. A database far from the function's region slows every page, because each page makes many queries.
- **Vercel plan.** The Hobby plan is for personal, non-commercial projects; a store that sells needs a paid plan.
- **Read-only files.** Plugins and themes can't be installed or updated from the admin (`DISALLOW_FILE_MODS`); change them in this repository instead. Existing media is served from the repository. New uploads need ServerlessWP's Vercel Blob storage (see the README, "Media uploads on Vercel Blob").
- **It is the demo, exactly.** The demo store notice, the fictional products and texts, the "Pay on delivery (demo)" payment method, the test order and the test contact entry all go live as they are.
- **Novamira is active.** It lets the Novamira CLI and AI tools run PHP on the site through the connected accounts. Decide whether you want that on the public site.
- **Secret keys.** The WordPress keys and salts in `wp-config.php` came with the starter and are committed. If this repository is public, replace them.
