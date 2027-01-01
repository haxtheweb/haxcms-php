[![Project Status: Active – The project has reached a stable, usable state and is being actively developed.](https://www.repostatus.org/badges/latest/active.svg)](https://www.repostatus.org/#active)
[![tests](https://github.com/haxtheweb/haxcms-php/actions/workflows/tests.yml/badge.svg?branch=master)](https://github.com/haxtheweb/haxcms-php/actions/workflows/tests.yml?query=branch%3Amaster)
[![OpenSSF Scorecard](https://api.securityscorecards.dev/projects/github.com/haxtheweb/haxcms-php/badge)](https://securityscorecards.dev/viewer/?uri=github.com/haxtheweb/haxcms-php)
[![License](https://img.shields.io/github/license/haxtheweb/haxcms-php)](https://github.com/haxtheweb/haxcms-php/blob/master/LICENSE.md)
[![Contributor Covenant](https://img.shields.io/badge/Contributor%20Covenant-2.1-4baaaa.svg)](/CODE_OF_CONDUCT.md)
[![Community Support](https://badgen.net/badge/support/community/cyan?icon=awesome)](/SUPPORT.md)
[![Discord](https://badgen.net/badge/icon/discord?icon=discord&label)](https://discord.gg/aCGxmRHEJP)
[![#HAXTheWeb](https://img.shields.io/badge/-HAXTheWeb-999999FF?style=flat&logo=data:image/svg%2bxml;base64,PHN2ZyBpZD0iZmVhMTExZTAtMjEwZC00Y2QwLWJhMWQtZGZmOTQyODc0Njg1IiBkYXRhLW5hbWU9IkxheWVyIDEiIHhtbG5zPSJodHRwOi8vd3d3LnczLm9yZy8yMDAwL3N2ZyIgdmlld0JveD0iMCAwIDE4NC40IDEzNS45NyI+PGRlZnM+PHN0eWxlPi5lMWJjMjAyNS0xODAwLTRkYzItODc4NS1jNDZlZDEwM2Y0OTJ7ZmlsbDojMjMxZjIwO308L3N0eWxlPjwvZGVmcz48cGF0aCBjbGFzcz0iZTFiYzIwMjUtMTgwMC00ZGMyLTg3ODUtYzQ2ZWQxMDNmNDkyIiBkPSJNNzguMDcsODMuNDVWNTVIODYuMnY4LjEzaDE2LjI2djQuMDdoNC4wN1Y4My40NUg5OC40VjY3LjE5SDg2LjJWODMuNDVaIi8+PHBvbHlnb24gcG9pbnRzPSIxNTMuMTMgNjMuNyAxNTMuMTMgNTEuMzkgMTQwLjU0IDUxLjM5IDE0MC41NCAzOS4wOSAxMjcuOTUgMzkuMDkgMTI3Ljk1IDI2Ljc5IDEwMi43OCAyNi43OSAxMDIuNzggMzkuMDkgMTE1LjM2IDM5LjA5IDExNS4zNiA1MS4zOSAxMjcuOTUgNTEuMzkgMTI3Ljk1IDYzLjcgMTQwLjU0IDYzLjcgMTQwLjU0IDc2IDEyNy4zNiA3NiAxMjcuMzYgODguMyAxMTQuNzggODguMyAxMTQuNzggMTAwLjYxIDEwMi4xOSAxMDAuNjEgMTAyLjE5IDExMi45MSAxMjcuMzYgMTEyLjkxIDEyNy4zNiAxMDAuNjEgMTM5Ljk1IDEwMC42MSAxMzkuOTUgODguMyAxNTIuNTQgODguMyAxNTIuNTQgNzYgMTY1LjcyIDc2IDE2NS43MiA2My43IDE1My4xMyA2My43Ii8+PHBvbHlnb24gcG9pbnRzPSIzMy4xMyA2My43IDMzLjEzIDUxLjM5IDQ1LjcyIDUxLjM5IDQ1LjcyIDM5LjA5IDU4LjMxIDM5LjA5IDU4LjMxIDI2Ljc5IDgzLjQ4IDI2Ljc5IDgzLjQ4IDM5LjA5IDcwLjg5IDM5LjA5IDcwLjg5IDUxLjM5IDU4LjMxIDUxLjM5IDU4LjMxIDYzLjcgNDUuNzIgNjMuNyA0NS43MiA3NiA1OC44OSA3NiA1OC44OSA4OC4zIDcxLjQ4IDg4LjMgNzEuNDggMTAwLjYxIDg0LjA3IDEwMC42MSA4NC4wNyAxMTIuOTEgNTguODkgMTEyLjkxIDU4Ljg5IDEwMC42MSA0Ni4zMSAxMDAuNjEgNDYuMzEgODguMyAzMy43MiA4OC4zIDMzLjcyIDc2IDIwLjU0IDc2IDIwLjU0IDYzLjcgMzMuMTMgNjMuNyIvPjwvc3ZnPg==)](https://haxtheweb.org/)

# HAX
The authoring experience of HAX and the ability to make fast, static file backed websites rapidly.
Get all the details you want on [HAXTheWeb.org](https://haxtheweb.org/)!
HAX seeks to be the smallest possible back-end CMS to make HAX work and be able to build websites with it. Leveraging JSON Outline Schema, HAX is able to author multiple pages, which it then writes onto the file system. This way a slim server layer is just for basic authentication, knowing how to save files, and placing them in version control.

## Onboarding

New to the HAX ecosystem? **[Start here](https://github.com/haxtheweb/issues/blob/master/CONTRIBUTING.md)** — the single onboarding guide covers prerequisites, cloning the core repos, installing, and running each project locally (including the PHP/container path for this repo).

## Who HAXcms is for

- **Faculty, instructors, and course designers** — author course sites, OER materials, and microsites in the browser with HAX, then publish them anywhere.
- **Instructional designers and content teams** — build accessible, standards-based pages out of web components, with no build tooling to maintain.
- **Campus IT and system administrators** — a self-hosted, database-free PHP 8.3+/Apache 2.4 stack: flat files, git-backed publishing, a JWT-authenticated v1 REST API, and configuration-driven deployment profiles.
- **Students and learners** — consume fast, offline-capable, WCAG-aligned static sites on any device.
- **Hosted-platform users** — Reclaim Hosting/Reclaim.cloud 1-click installs and HAXiam managed spaces for institutions that want HAX without self-hosting.

## Features
- All the UX of HAX brought to a small CMS
- Incredibly simple, readable file structure of flat HTML files and lightning fast, high scale micro-sites
- cdn friendly configuration
- 0 config, 100% offline capable, PWA generation
- clean, simple theme layer abstracted from content
- No database (simple `.json` files help manage relationships, all pages html+webcomponents)
- Files you can reach out and touch, fork, and theme with ease!
- Support for multiple sites
- automatic git repo creation and management (never touch commandline again, but dive in if you really needed)
- Built in gh-pages publishing
- Support for PHP and Express based backends

# Hosted solutions

## Reclaim Hosting / Cloud
- https://reclaimhosting.com/ - 1 click install via cPanel (low cost, quick and easy to setup)
- https://reclaim.cloud/ - 1 click install for a high scale / dedicated resources

# HAXiam
- HAX can also be installed in a "[HAXiam](https://github.com/haxtheweb/haxiam)" configuration where institutional users automatically get their own HAX spaces to work in by logging in.
- Contact via issue queue if interested in this solution and collaborating to improve it's deployment methodology
- To let plugins send mail (Forms telling a site's owner about a submission), set one mail server for the whole instance in `_iamConfig/iamConfig.php` or `/var/IAMCONFIG.php`, where `$HAXCMS` is available. Nobody can see or change it from their own space, and HAXcms's own Email settings and sign-in links stay off. `port` is 587 and `security` is `starttls` unless you set them (`tls` and `none` are the others). `address` is the address people edit at; leave it out and it comes from `IAM_PROTOCOL`, `IAM_EMPOWERED` and `IAM_BASE_DOMAIN`. A setting that is not right turns mail off and is named in the PHP error log.

```php
if ($HAXCMS) {
  $HAXCMS->config->mail = array(
    'host' => 'smtp.example.edu',
    'username' => 'hax',
    'password' => 'PASSWORD',
    'fromAddress' => 'hax@example.edu',
    'fromName' => 'HAX',
  );
}
```

# Requirements (PHP)
- Supports PHP 8.3+
- Requires `curl`, `zip`, `gd`, and `xml` modules be installed
- Apache 2.4
# Requirements (Node.js)
- The Node.js backend is its own project: https://github.com/haxtheweb/haxcms-nodejs

# Local development
- `npm run dev` starts this repo in [DDEV](https://ddev.com/) (`.ddev/config.yaml`) and opens it; log in with `admin` / `admin`.

## Quick Install
```bash
$ curl -fsSL https://raw.githubusercontent.com/haxtheweb/haxcms-php/master/scripts/haxcmsme.sh -o haxcmsme.sh && bash haxcmsme.sh
```
## Installation Guides
- https://haxtheweb.org/get-started covers the other ways to get HAX running.

### Ubuntu server
On Ubuntu 24.04 or 26.04, the installer sets up Apache and the PHP that ships with that release (8.3 and 8.5), with PHP-FPM and the extensions HAXcms needs:
```bash
sudo git clone https://github.com/haxtheweb/haxcms-php.git /var/www/html
sudo bash /var/www/html/scripts/install/ubuntu24.04.sh   # or ubuntu26.04.sh
sudo bash /var/www/html/scripts/haxtheweb.sh <username> <password> [email]   # site folders and the admin user
```

### GitHub Codespaces
- Go to this repo's `Code` button → `Codespaces` tab → `Create codespace on master`.
- The devcontainer automatically installs dependencies, points Apache at the checked-out code, and seeds a super user (`admin`/`admin` - change this after first login!).
- Once the container finishes starting, a browser preview for port 80 opens automatically with the running site.
- This also works from the lightweight `github.dev` editor: `github.dev` itself has no compute, but its `Code → Codespaces` menu launches the same devcontainer described here.

### Containers
- Clone this repo: `git clone https://github.com/haxtheweb/haxcms-php.git`
- Install a server container (recommended). Here are some options (We support 'em all!):  
  - [docker](https://docs.docker.com/get-started/get-docker/)
  - [ddev](https://ddev.readthedocs.io/en/latest/#installation)
  - [lando](https://docs.devwithlando.io/installation/installing.html)
  - [vagrant](https://www.vagrantup.com/downloads.html)
- Open a terminal window, go to the directory where you downloaded your container app and type `ddev start` (for ddev) or `lando start && lando magic` (for lando) or `vagrant up` (for vagrant).
- Go to the link any of them give you in a browser.
- Username/password is `admin`/`admin` to get building out static sites locally that you can push up anywhere!
- Click the icon in the top-right and you're off and running!
#### The HAXcms image
The image keeps your data in four volumes: `/var/www/html/_config` (settings, keys and the account), `/var/www/html/_sites`, `/var/www/html/_archived` and `/var/www/html/_published`. `/var/www/html/_config` is a link, so what you mount there is kept outside the web root, in `/var/lib/haxcms/_config`. Mount it at the link, not there.

Without more, the installer is waiting when you open it. To have a container set itself up, give it an account:

```bash
docker run -p 8080:80 \
  -v haxcms-config:/var/www/html/_config -v haxcms-sites:/var/www/html/_sites \
  -v haxcms-archived:/var/www/html/_archived -v haxcms-published:/var/www/html/_published \
  -e HAXCMS_INSTALL_USERNAME=admin -e HAXCMS_INSTALL_PASSWORD='<strong secret>' \
  haxcms-php
```

- These are read once, on the first start. Change the password in HAXcms afterwards, and it stays changed.
- `HAXCMS_INSTALL_PASSWORD_FILE` names a file with the password instead, for a Docker secret.
- `HAXCMS_INSTALL_EMAIL` is suggested to the account after signing in.
- `HAXCMS_INSTALL_SITES=one` makes it [one site at the web root](#one-site-at-the-web-root).
- A password the installer would refuse stops the container, and its log says why.

### MAMP
- Download [MAMP](https://www.mamp.info/)
- Download this repo https://github.com/haxtheweb/haxcms-php/archive/master.zip
- Place HAXcms files in the htdocs folder of MAMP.
- Turn MAMP on and click "My website"
- Copy the password it gives you, click to access HAX and then HAX YOUR WEB!
## One site at the web root

HAXcms can hold a single site at its own address, with the editor and everything else behind it. Choose **One site** in the installer. Until you make the site, the address shows the workbench, where you pick a Kit or a theme. After that the address is the site. Turn on the login link (**Site Settings, SEO**) to sign in from any page, and use **System Settings** in your user menu for email, plugins and scheduled jobs.

- It works at a domain's root (`example.com`) and in a folder (`example.com/course/`).
- The site's files are in `_sites/<name>/` and your settings in `_config/`, as in any HAXcms, so a container's volumes stay the same.
- The choice is made when you install. `_config/config.json` then has `"singleSite": true`.
- Pages can't have an address that starts with `system/`: that is where HAXcms is.
- A host that installs HAXcms for people sends `sites=one` along with its request to `install.php`.
- It needs Apache, where the `.htaccess` HAXcms comes with does the work through a link named `_site`. HAXcms makes and keeps it, so the web server has to be able to write in HAXcms' own folder.

## Public address

- `HAXCMS_PUBLIC_URL` is the address people reach this install at, as an environment variable of the web server (e.g.
  `https://hax.example.edu`). A site with no Domain of its own uses it, plus the
  sites folder and the site's name (not with one site at the web root), wherever a plugin has to write a full address:
  RSS and Atom feeds, calendar files, webhooks. With neither set those leave the
  address out or write nothing, since a made-up one would lead nowhere. Set
  `HAXCMS_SITES_PATH` too when sites aren't served under `/sites/`.

## Email
Sign-in links, and plugins that write to a site's owner, need a mail server. [EMAIL.md](EMAIL.md) says how to set one up, and which DNS records (SPF, DKIM and DMARC) keep messages out of spam.

## Scheduled jobs
Plugins can have jobs that run on a schedule, such as deleting old form submissions. They run on their own after page requests, once the person has their page, so there is nothing to set up. A page answered from the page cache never starts one.

A site with few visitors, or PHP running inside Apache rather than PHP-FPM, is better off with cron. Run the script as the user the web server runs as (often `www-data`), never as root:

```
*/5 * * * * www-data php /path/to/haxcms/system/backend/php/scripts/run-schedules.php
```

Once cron does it, you can turn the other way off in `_config/config.json` with `"scheduler": { "automatic": false }`. **System Settings, Scheduled jobs** lists every job, how it last went and when it is next due, and runs one when you ask. The script does the listing with `--list`. Times are in the time zone PHP is set to (`date.timezone`).

On HAXiam only cron starts jobs: one line runs them for everyone, and HAXiam's installer adds it (see its README, Scheduled jobs).

## Upgrading

The admin panel's **Status** page tells you when a newer release or a security fix is out, and shows the steps for your kind of install. HAXcms never updates itself from the web server. Upgrades run from a shell, as the user who owns the files:

```bash
php scripts/platform-upgrade.php status             # installed vs latest, security advisories
php scripts/platform-upgrade.php upgrade --dry-run  # what would change
php scripts/platform-upgrade.php upgrade            # back up code, upgrade, check
php scripts/platform-upgrade.php verify             # code files vs the release manifest
php scripts/platform-upgrade.php rollback           # undo the last upgrade
```

The upgrader downloads the release archive from GitHub, checks it against the release's `SHA256SUMS` and `platform-manifest.json`, backs up the code files it will change to `_config/platform-upgrade/backups/`, and replaces only code files. Site data (`_config`, `_sites`, `_published`, `_archived`) is never touched. Code files you changed by hand stop the upgrade until you pass `--overwrite-modified`. On HAXiam (`haxiam-managed`) deployments the host manages HAXcms, so `upgrade`, `verify` and `rollback` refuse to run and the Status page skips update checks. A git checkout is updated with git instead (`git fetch --tags && git checkout <version>`); the upgrader refuses to write into one. No shell? Download the release zip, back up those four folders, and unzip it over the install; then run `verify` later, or check the Status page.

## Scope
Generate `.html` files which have only "content" in them. Meaning the contents of the page in question. A simple method of adding new pages and managing the organization of those pages into a simple hierarchy (outline). Support for multiple mini web sites so that you can write a lot about different topics. HAXcms is only intended to be a micro-site generator and play nicely with the rest of the HAX ecosystem without needing a monster CMS in order to utilize it.

## Usage
Go to `yoursite.com` and login with the username and password you entered in the `_config/config.php` by clicking on the login icon

## Windows
[Cygwin command line](https://www.cygwin.com/) is lightly tested, but slower than true Bash environment.

### Windows Install
To properly configure git endlines for Windows, run this configuration
```bash
$ git config --global core.autocrlf true
```
## Testing

This repo has a DDEV-based end-to-end test suite (browser-driven via puppeteer-core + system Chrome) ported from `haxcms-nodejs/test/e2e`. It covers login, create-site, archive-site, edit-content, export-site, and page-management flows against the PHP backend served by DDEV.

```bash
npm install          # devDependencies (puppeteer-core, sharp, axe-core, pixelmatch, pngjs, fs-extra, axios)
ddev start           # seeds admin/admin via the post-start hook
npm run test:e2e     # serialized (tests share one DDEV instance + fixed site name)
```

See [`test/e2e/README.md`](test/e2e/README.md) for full details, including the **PHP-specific `/sites/` vs `/_sites/` editor base path difference** (PHP dynamically picks `sitesDirectory='sites'` via the `/sites` symlink; NodeJS hardcodes `'_sites'`) — the key porting difference that affects editor-flow tests.

## MCP and deployment profiles
- MCP policy defaults are controlled via `_config/config.json`.
- New installs include:
  - `deploymentProfile`: `single-site`, `self-hosted-multi-site`, or `haxiam-managed`
  - `mcp.enabled`: global MCP toggle
  - `mcp.readOnly`: write-protection toggle for future MCP write tools
- Default behavior:
  - MCP is disabled on every profile unless `mcp.enabled` is explicitly `true`.
  - Once enabled, MCP stays read-only unless `mcp.readOnly` is explicitly `false`.
# Get Help / Issues / Support
- Discord Channel - https://discord.gg/aCGxmRHEJP
- Unified issue queue - https://github.com/haxtheweb/issues/issues
- Using Merlin directly in any HAX spaces and type "Issue" to jump start a report!

## Watch and Learn more about HAX here:
- Try Hax: https://hax.cloud
- HAXCellence https://haxtheweb.org/what-is-hax
- Youtube channel - https://www.youtube.com/@haxtheweb

# Related links and tech
- [NPM Package list](https://www.npmjs.com/org/haxtheweb)
- [HAXcms (NodeJS)](https://github.com/haxtheweb/haxcms-nodejs)
- [HAXcms (PHP)](https://github.com/haxtheweb/haxcms-php)
- [Storybook docs](https://open-apis.hax.cloud/)
- [HAX [dot] PSU](https://hax.psu.edu)
- [HAX doc site](https://haxtheweb.org/)
- [HAX + 11ty](https://github.com/haxtheweb/hax11ty)


![HAX Future Traveler](https://raw.githubusercontent.com/haxtheweb/art/refs/heads/main/haxtheweb/hax-future-traveler.jpg)
