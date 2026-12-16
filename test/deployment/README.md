# Deployment checks

Runbook rows that run against a real deployment (dev, then staging, then a
read-only pass on production after launch) in a real Chrome that you have
already signed in to. They find what local tests can't: server config,
HAXiam sign-in and tenancy, `/cdn/`, caching and content synced from
production. Tracks haxtheweb/issues#3466.

Nothing here signs in, stores a password or names a host. Hosts come from the
environment, so keep them out of committed files, issues and PRs.

## Guards

- Every navigation and every write is checked against
  `HAX_DEPLOY_ALLOWED_HOSTS` (and `HAX_DEPLOY_ALLOWED_PATH` when set). Any
  other address stops the check before it acts.
- The data checks write only with `HAX_DEPLOY_WRITE=1`, and only to a site
  whose folder name starts with `e2e`. Every page they make is titled with
  the run's stamp and deleted at the end (it goes to the site's trash).
- `guard.test.cjs` tests the guard itself and needs no browser.

## Run

1. Start Chrome with a test profile and a debugging port, then sign in to
   the deployment in it:

   ```bash
   google-chrome --remote-debugging-port=9222 --user-data-dir="$HOME/.hax-deploy-profile"
   ```

2. Set the environment. Use your own values; don't commit them.

   ```bash
   export HAX_DEPLOY_ALLOWED_HOSTS="<dev host>,<staging host>"
   export HAX_DEPLOY_ALLOWED_PATH="/<your user path>/"   # optional
   export HAX_DEPLOY_HOME="https://<dev host>/<your user path>/"
   export HAX_DEPLOY_E2E_SITE="https://<dev host>/<your user path>/sites/e2e-checks/"
   export HAX_DEPLOY_LEGACY_URLS="https://…/page-one,https://…/page-two"
   export HAX_DEPLOY_SHOWS_VERSION=1   # dev only: it shows its server version on purpose
   export HAX_DEPLOY_CONSENT_PAGE="https://…/a-page-with-a-youtube-video"   # optional
   ```

3. Run:

   ```bash
   npm run test:deploy:guard   # no browser
   npm run test:deploy:smoke   # read-only: safe on production
   HAX_DEPLOY_WRITE=1 npm run test:deploy:data   # writes to the e2e site only
   HAX_DEPLOY_WRITE=1 npm run test:deploy:ops    # makes e2e-ops-* sites, then archives them
   ```

The checks connect to your Chrome and leave it running when they finish.

## What runs

| File | Writes | Rows |
| --- | --- | --- |
| `smoke.deploy.test.cjs` | No | Workbench loads clean; Apache version hidden (including the 431 page); `/cdn/` assets load; legacy pages render with every element defined; 12 no in-app upgrade or update check on a managed deployment; 13 a signed-out visitor reaches no video or tracking host before agreeing (needs `HAX_DEPLOY_CONSENT_PAGE`) |
| `data-safety.deploy.test.cjs` | e2e site only | D1 parent delete keeps children; D2 untouched slugs stay; D4 Structure lock saved; D6 trash and restore; D10 two page saves at once |
| `operations.deploy.test.cjs` | e2e site, and `e2e-ops-*` sites it makes | 4 create site; site copy; archive and restore; 9 content save keeps the page-break; page duplicate; 10 upload stored, served, removed; page exports (html, md, json, yaml, pdf, docx); site exports (html, md, docx, epub) |

The data checks act through the editor's own client (the same requests
Structure and page saves send) and judge the result from `site.json` and page
files read back over HTTP, never from what the screen shows.

`operations.deploy.test.cjs` makes a new `e2e-ops-<time>` site and a copy of
it on every run and archives both at the end, since there is no site delete.
Clear old `e2e-ops-*` entries out of the archive now and then.

## Running a row from the Claude in Chrome side panel

An agent working through these rows by hand in the side panel can do every
row the person could, including uploads (row 10). Its file tools have two
limits that look like "uploads don't work" but are not HAX or the server:

- The upload tool only accepts a file the person attached in the chat, or a
  screenshot the agent just took. It cannot upload a file the agent made.
- Its element finder cannot see inside shadow DOM, and a simulated drop lands
  on the outer element. HAX's upload input and drop zones are inside shadow
  roots (`hax-tray > hax-tray-upload > simple-file-upload > input`), so the
  tool cannot target them directly, and dropping a screenshot on "Upload
  Media" does nothing.

The way in is HAX's own file input, reached from page JavaScript. Everything
from that input onward is the editor's real upload path: the same request,
checks and insert a person dragging in a file gets. Use a site whose folder
starts with `e2e`, as the scripted checks do.

1. Open the site, turn on edit mode and open the Blocks tray (the Upload
   Media area at its top must be showing).
2. Get a file into the page, one of three ways:
   - **A screenshot** (an image upload with nothing attached). Add a visible
     stepping-stone input to the page, find it, and upload the screenshot
     to it:

     ```js
     const b = document.createElement('input')
     b.type = 'file'
     b.id = 'agent-upload-bridge'
     b.setAttribute('aria-label', 'Agent upload bridge')
     b.style.cssText = 'position:fixed;right:8px;bottom:8px;z-index:2147483647'
     document.body.appendChild(b)
     ```

     Find "Agent upload bridge", take a screenshot, then upload it to that
     ref with a **`.jpg`** name: screenshots arrive as JPEG, and HAX refuses
     a file whose name and contents disagree.
   - **A file the person attached** (a PDF, video or document, to cover
     other types). Same stepping-stone input, filled with the attached file
     by the file upload tool.
   - **A file made in the page**, when neither is needed:

     ```js
     const c = document.createElement('canvas')
     c.width = 320; c.height = 120
     c.getContext('2d').fillText('runbook upload test', 40, 68)
     const made = new File([await new Promise((r) => c.toBlob(r, 'image/png'))],
       'runbook-upload-test.png', { type: 'image/png' })
     ```

3. Hand the file to HAX's input and fire `change`:

   ```js
   const inputs = []
   const walk = (root) => root.querySelectorAll('*').forEach((el) => {
     if (el.localName === 'input' && el.type === 'file' &&
         el.getRootNode().host?.localName === 'simple-file-upload') inputs.push(el)
     if (el.shadowRoot) walk(el.shadowRoot)
   })
   walk(document)
   const target = inputs.find((el) => el.getRootNode().host.offsetParent)
   const bridge = document.getElementById('agent-upload-bridge')
   const file = bridge ? bridge.files[0] : made
   const dt = new DataTransfer()
   dt.items.add(file)
   target.files = dt.files
   target.dispatchEvent(new Event('change', { bubbles: true, composed: true }))
   bridge?.remove()
   ```

4. Judge it the way the scripted row does, never from the screen alone:
   `POST <site>/x/api/v1/files` answers 200 (read the network log), HAX
   inserts the file as a block, and `<site>/files/<name>` fetched with
   `cache: 'no-store'` answers 200 with the right type and the same size.
   Then remove the file (Files tab) and discard or save the page as the row
   says.
