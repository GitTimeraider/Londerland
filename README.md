<p align="center"><img src="https://github.com/GitTimeraider/Assets/blob/main/Londerland/img/Londerland_1.png?raw=true" alt="Londerland" width="420"></p>

#### Disclaimer: 
While guided and checked, AI is responsible for half of the coding. Development is also 100% for own personal use. If you want personal changes, please fork it for your own use/development.
__________________________________

**Londerland** is a self-hosted web portal you can put on the internet as your own website:
one address with your own name, logo and look, where visitors see public pages and members log in
for more. It works just as well as the private start page for your home network, but it is built to feel like a
website, not like a wall of server tiles.

- **Public when you want it.** Guests (visitors who are not logged in) get their own tabs and their own start page,
  so the same address serves a public site for everyone and private pages for members.
- **Your site, your style.** Set the page title and description that browsers and search engines show, your logo
  and favicon, a theme and colours, a login page with your own wallpaper, a splash screen, and your own CSS and JavaScript.
- **Pages, not just links.** Every tab shows a web page inside the site, or opens it in a new window, and each group
  can have its own start tab. Ctrl+Alt+click a website tab in the side menu to show it next to the open tab
  (split view), with its own reload, new browser tab, main view and close buttons and a divider to resize it.
- **Members and groups.** Every tab is shown only to the groups you choose.
- **AI Chat** for logged in members, with any OpenAI-compatible server.

<p align="center"><img src=".github/screenshots/main.png" alt="Londerland main screen with a Bookmarks tab, in the dark style" width="900"></p>

## Screenshots

All screenshots use the default dark style. Click a picture to see it full size.

| | |
|---|---|
| **Login page** (what visitors see) | **Side menu** with tabs sorted into categories |
| [<img src=".github/screenshots/login.jpg" alt="Login page" width="430">](.github/screenshots/login.jpg) | [<img src=".github/screenshots/navigation.png" alt="Side menu opened with the Media and Infrastructure categories" width="430">](.github/screenshots/navigation.png) |
| **Command palette** (Ctrl+K) | **AI Chat** |
| [<img src=".github/screenshots/command-palette.png" alt="Command palette searching tabs, bookmarks and settings" width="430">](.github/screenshots/command-palette.png) | [<img src=".github/screenshots/ai-chat.png" alt="AI Chat panel with a conversation" width="430">](.github/screenshots/ai-chat.png) |
| **My Stats** (achievements, level and daily quests) | **Settings > Tab Editor** |
| [<img src=".github/screenshots/my-stats.png" alt="My Stats page" width="430">](.github/screenshots/my-stats.png) | [<img src=".github/screenshots/settings-tabs.png" alt="Tab Editor in the settings" width="430">](.github/screenshots/settings-tabs.png) |
| **Settings > Customize** | **Settings > Plugins** |
| [<img src=".github/screenshots/settings-customize.png" alt="Customize Appearance in the settings" width="430">](.github/screenshots/settings-customize.png) | [<img src=".github/screenshots/settings-plugins.png" alt="Active plugins in the settings" width="430">](.github/screenshots/settings-plugins.png) |

<details>
<summary><strong>On a phone</strong></summary>
<p align="center"><img src=".github/screenshots/mobile.png" alt="Londerland on a phone" width="300"></p>
</details>

## Features

- **Tabs** for pages and web apps, shown inside Londerland (iFrame) or opened in a new window, sorted into categories,
  with a start tab per group.
- **Visitors and members**: guest access, local accounts, e-mail (PHPMailer), groups that decide who sees what,
  login lockout after failed attempts and e-mails about new device logins.
- **Sign in** with a local account, LDAP, FTP or OpenID Connect (Authentik, Keycloak, PocketID, Zitadel),
  with optional two-factor authentication, and reverse proxy authentication (Nginx `auth_request`, Traefik/Caddy forward auth)
  using `api/v2/auth`.
- **Login only from your own networks** if you want ([details below](#login-only-from-your-own-networks)).
- **Your own pages**, written in Markdown inside Londerland, with a preview ([details below](#pages)).
- **Light, dark or the device's setting**, chosen by the site and by each visitor ([details below](#light-and-dark)).
- **Visitor statistics** without cookies or stored addresses, kept on your own server ([details below](#visitor-statistics)).
- **Look and feel**: themes, colours, title, description, logo, favicon, login page and splash screen, custom CSS and JavaScript.
- **Website**: an announcement bar, and search engine and link preview settings with robots.txt, sitemap.xml and security.txt
  ([details below](#website-announcement-and-seo)).
- **Command palette**: press Ctrl+K (Cmd+K on a Mac) to jump to any tab, bookmark, settings page or action ([details below](#command-palette)).
- **AI Chat** with web search, reading web pages, image generation, voice, tools (MCP) and read-only public links to a chat ([details below](#ai-chat)).
- **Achievements and My Stats**: badges, XP, levels and daily quests for using Londerland, and a page with statistics about your own account ([details below](#achievements-and-my-stats)).
- **Bookmarks**: a page with your favourite links in categories, with icons, colours, search, and import and export of browser bookmark files ([details below](#bookmarks)).
- **Easter eggs**: a few hidden surprises for visitors and members to find ([details below](#easter-eggs)).
- **Works on phones and tablets.**
- **Admin tools**: scheduled backups, a log viewer, an audit log of who changed what ([details below](#audit-log)), an image manager
  and a built-in API with documentation (`/docs`).

## Using it as a public website

1. Install it (see below) and finish the setup wizard.
2. Put it behind a reverse proxy with HTTPS (for example Nginx Proxy Manager, Caddy or Traefik) and point your domain at it.
   Do not expose the container's port to the internet without HTTPS: with the proxy on the same machine, publish it as
   `127.0.0.1:80:80`, so nobody can go around the proxy.
3. In Londerland, open **Settings > Customize** and set the title, description, logo, favicon, theme and login page.
4. Write the pages visitors should see under **Settings > Tab Editor > Pages** ([details below](#pages)), or add existing
   web pages as tabs under **Settings > Tab Editor > Tabs**, and set their group to **Guest**.
   Mark one of them as the default tab: that is the page visitors land on. Everything else stays for members only.
5. Under **Settings > Customize > Website > SEO & Sharing**, fill in the public address of the site so link previews,
   the canonical link and the sitemap use it ([details below](#website-announcement-and-seo)).

Visitors who are not logged in can only use the parts of the API that the site itself needs for them: the login page and
its sign-in methods, the tabs open to guests (and, for a Bookmarks tab, its bookmarks), reverse proxy auth (`api/v2/auth`),
`robots.txt`, the sitemap and shared AI chats. Everything else under `/api/v2/` (status, plugin list, settings and so on)
answers `401 Not Authorized` unless you are logged in or send the API key in the `Token` header. The API documentation (`/docs`) is for admins only.

## Install with Docker

The image is built by this repository and published to the GitHub Container Registry as
`ghcr.io/gittimeraider/londerland:latest`.
Everything Londerland needs is inside the image: the container downloads nothing when it is built or when it starts.

Ready-to-use examples are in the repository root:

- [`docker-compose.yml`](docker-compose.yml) for Docker Compose
- [`docker-run.sh`](docker-run.sh) for plain `docker run`

### Docker Compose

Run these commands in a terminal on your Docker host (for example an SSH session), in an empty folder:

1. Create the data folder and give it to the user the container will run as (here user `99`, group `100`):

   ```bash
   mkdir -p londerland-data
   sudo chown -R 99:100 londerland-data
   ```

2. Save this as `docker-compose.yml` in the same folder:

   ```yaml
   services:
     londerland:
       image: ghcr.io/gittimeraider/londerland:latest
       container_name: londerland
       user: "99:100"
       security_opt:
         - no-new-privileges:true
       cap_drop:
         - ALL
       ports:
         - "80:80"
       environment:
         - TZ=Etc/UTC
       volumes:
         - ./londerland-data:/var/www/html/data
       restart: unless-stopped
   ```

3. Start it:

   ```bash
   docker compose up -d
   ```

### docker run

In a terminal on your Docker host, in the folder where the `londerland-data` folder should be:

```bash
mkdir -p londerland-data
sudo chown -R 99:100 londerland-data

docker run -d \
  --name londerland \
  --user 99:100 \
  --security-opt=no-new-privileges:true \
  --cap-drop=ALL \
  -p 80:80 \
  -e TZ=Etc/UTC \
  -v "$(pwd)/londerland-data:/var/www/html/data" \
  --restart unless-stopped \
  ghcr.io/gittimeraider/londerland:latest
```

### First start

Open `http://<your-server-ip>` in a browser. The setup wizard starts. It asks for a setup code, which shows that the server is
yours. Read it in a terminal on the Docker host:

```bash
docker logs londerland 2>&1 | grep "Setup code"
```

If the wizard ever appears on a site that was already set up, Londerland cannot find its data folder: do not run the wizard,
but check the volume. In the database step, use a folder inside the data volume,
for example `/var/www/html/data/db/`, so the database is kept when the container is replaced.

### Settings

| Setting | Example | What it does |
|---|---|---|
| `--user` / `user:` | `99:100` | The user and group the container runs as. Everything in the data folder gets this owner. Leave it out to run as root (see below). |
| `--security-opt` / `security_opt:` | `no-new-privileges:true` | Stops processes in the container from gaining extra rights. Works with and without `--user`. |
| `--cap-drop` / `cap_drop:` | `ALL` | Removes all Linux capabilities. Works as it is with `--user`; as root, add back the four listed below. |
| `-p` / `ports:` | `8080:80` | `<port on your machine>:<port in the container>`. |
| `-e TZ` / `environment:` | `TZ=Europe/Amsterdam` | Time zone for logs and scheduled jobs ([list of names](https://en.wikipedia.org/wiki/List_of_tz_database_time_zones)). Defaults to `UTC`. |
| `-e LONDERLAND_PORT` | `8080` | The port Londerland listens on **inside** the container (default `80`). Only needed with `--network host`, rootless Docker or Docker older than 20.10; then also change the right side of `-p`. |
| `-e LONDERLAND_LOGIN_ALLOWED_IPS` | `192.168.1.0/24,10.8.0.0/24` | Only these IPs and subnets (IPv4 or IPv6, comma separated) may log in. See [Login only from your own networks](#login-only-from-your-own-networks). Not set = login from anywhere. |
| `-e LONDERLAND_TRUSTED_PROXIES` | `172.18.0.0/16` | Your reverse proxy's IP or subnet. Only from these addresses is the `X-Forwarded-For` header believed. **Set this whenever Londerland runs behind a reverse proxy**: without it every visitor has the proxy's address in the logs, and nobody counts as "local" (local login bypass, skipping 2FA on the local network). |
| `-v` / `volumes:` | `./londerland-data:/var/www/html/data` | Your settings, database, logs, backups and uploaded images. Keep this folder to keep your setup. |

**Running as a user (`--user`)**: the data folder on your host must belong to that user before the container starts
(`sudo chown -R 99:100 londerland-data`). If it does not, the container stops and its log (`docker logs londerland`) tells you the
exact `chown` command to run. Nothing in the container needs root in this mode.

**Running as root (no `--user`)**: at start the container gives the data folder to its own web user (`www-data`, uid 33),
and the web server and scheduled jobs run as that user.

**Capabilities (`--cap-drop=ALL`)**:

| How you run it | Capabilities to add back |
|---|---|
| With `--user` (for example `99:100`) | None. `--cap-drop=ALL` works as it is. |
| As root (no `--user`) | `--cap-add=CHOWN --cap-add=DAC_READ_SEARCH --cap-add=SETUID --cap-add=SETGID` |

As root, `CHOWN` and `DAC_READ_SEARCH` let the container give the data folder (also folders in it that belong to someone else)
to `www-data`, and `SETUID` and `SETGID` let the web server and the scheduled jobs switch to that user.
In Docker Compose, put them under `cap_add:` (one per line, without `--cap-add=`).
Port 80 needs no capability on Docker 20.10 or newer; on older Docker, set `LONDERLAND_PORT` to a port above 1023.
If a capability is missing, the container stops and `docker logs londerland` says which ones to add.

### Login only from your own networks

Set `LONDERLAND_LOGIN_ALLOWED_IPS` to make logging in possible only from your home network, a VPN or a few fixed addresses:

```yaml
    environment:
      - LONDERLAND_LOGIN_ALLOWED_IPS=192.168.1.0/24,10.8.0.0/24,203.0.113.7
```

Visitors from any other address see a **Login not allowed** page (with the address Londerland sees for them) instead of the
login form. Every way of logging in is refused for them: username and password, OpenID Connect,
reverse proxy header login, registering, password recovery and the setup wizard. Pages and tabs meant for guests stay visible,
so the public part of your site keeps working. People who are already logged in stay logged in until their login expires.
Each refused attempt is written to Londerland's log.

**Behind a reverse proxy** (Nginx Proxy Manager, Traefik, Caddy, Cloudflare Tunnel, ...), every visitor connects through the proxy,
so Londerland only sees the proxy's address. Also set `LONDERLAND_TRUSTED_PROXIES` to the proxy's IP or Docker subnet:

```yaml
      - LONDERLAND_TRUSTED_PROXIES=172.18.0.0/16
```

Londerland then uses the visitor's address from the `X-Forwarded-For` header, but only for requests that come from those
proxies, so nobody can get in by sending that header themselves. Find the proxy's address with
`docker network inspect <network name>` (on the Docker host), or open the login page from outside: the blocked page shows the
address Londerland sees. If that is your proxy's address, `LONDERLAND_TRUSTED_PROXIES` is missing or wrong.
Do not put the proxy's address in `LONDERLAND_LOGIN_ALLOWED_IPS`, as that would allow everyone who comes through the proxy.

After changing these variables, recreate the container: `docker compose up -d` (Compose) or `docker rm -f londerland` and the
`docker run` command again.

### OIDC is down while Auto-Redirect to OIDC is on

With **Auto-Redirect to OIDC** turned on, the login page sends everyone straight to your OIDC provider (Authentik, Keycloak, ...).
If that provider is down, nobody can reach the username/password form that way. People who are already logged in stay logged in.
Two ways back in:

1. **Add `#noredirect` to the address**, for example `https://your-site/#noredirect`. The login page then shows the normal
   username/password form. This works best when guests have no tabs: otherwise Londerland opens the first guest tab and
   replaces `#noredirect` in the address, so open the login right away or use option 2.
2. **Turn the redirect off on the server** (always works). On the Docker host, run:

   ```bash
   docker exec londerland sed -i "s/'oidcAutoRedirect' => true/'oidcAutoRedirect' => false/" /var/www/html/data/config/config.php
   ```

   Reload the login page; no restart is needed. When OIDC works again, turn it back on under
   **Settings > System Settings > SSO > OIDC Global > Auto-Redirect to OIDC**.

### How OIDC accounts are linked to users

On someone's first OIDC login, Londerland links their provider account to the Londerland user with the same **email address**.
A matching username alone is not enough, because people can often choose their own username at the provider. After that first
login the link is fixed: a later change of username or email at the provider does not matter.

If a login ends with *Your account could not be linked*, a user with that username or email already exists, but the provider
did not confirm the same address. Give both accounts the same email, and make sure the provider sends
`email_verified: true` (some Authentik versions send `false` by default; change it in the email scope mapping).

The certificate of an `https://` provider is always checked. For a self-signed certificate or your own CA, put the CA certificate
(PEM) in `londerland-data/config/` and enter `/var/www/html/data/config/<file>` as **CA File** under
**Settings > System Settings > SSO > OIDC Global**.

### LDAP with SSL or TLS

Londerland refuses an LDAP server whose certificate is not trusted. For a self-signed certificate or your own CA, put the CA
certificate (PEM) in the data folder, for example `londerland-data/config/ldap-ca.pem`, and enter
`/var/www/html/data/config/ldap-ca.pem` under **Settings > System Settings > Main > Authentication > LDAP CA File**.
Then restart the container (`docker restart londerland`), as LDAP certificate settings are only read once.
The certificate must be valid for the host name you use. If LDAP is your only way to log in and nobody can get in after an
update, turn the check off on the Docker host until the CA file is in place, and restart the container:

```bash
docker exec londerland sed -i -e "/'ldapVerifyCert'/d" -e "s/^return \[$/return [\n'ldapVerifyCert' => false,/" /var/www/html/data/config/config.php
```

### Lost authenticator (2FA bypass code)

If a user with two-factor authentication (Google Authenticator) loses their authenticator, they log in with their username and
password and click **Get a one-time code from your admin** under the 2FA field. Londerland then writes a code to the
container log, never to the page:

```bash
docker logs londerland 2>&1 | grep "2FA bypass"
```

The user enters that code (like `ABCD-EFGH`) in the 2FA field. It works once, for 15 minutes, and does not turn 2FA off;
the user can do that afterwards in **Account Settings**. A new code can be requested once a minute.

### Updating

Londerland is updated by replacing the container with a newer image; your data stays in the `londerland-data` folder.

- Docker Compose (in the folder with `docker-compose.yml`): `docker compose pull && docker compose up -d`
- docker run: `docker pull ghcr.io/gittimeraider/londerland:latest`, then `docker rm -f londerland`, then run the `docker run` command again.

### Useful commands

- Logs: `docker logs -f londerland`
- A shell inside the running container: `docker exec -it londerland /bin/bash`

### Moving from Organizr

Londerland is based on Organizr and can take over an existing Organizr data folder:

1. Stop the Organizr container and make a copy of its `data` folder (the folder that holds `config/config.php`).
2. Start Londerland with that copy as its data folder (see above; with `--user`, `chown` the copy first).
3. Log in again. Londerland converts the configuration once and keeps the original file as `data/config/config.before-londerland.php`.

Things that change for existing setups:

- Everybody has to log in once more, because the login cookies have new names.
- Reverse proxy authentication sends `X-Londerland-User`, `X-Londerland-Email` and `X-Londerland-Group` instead of the old `X-Organizr-*` headers, and the `organizr-auth` route is now `londerland-auth`. Update your proxy configuration if you use them.
- Logging in with Plex, Emby or Jellyfin, Plex and Jellyfin single sign-on, and importing users from them are not available.
  If Organizr used one of them as its login backend, Londerland switches to its own passwords (their settings and saved Plex
  tokens are removed). Users who only ever logged in that way need a Londerland password: an admin sets one under
  **Settings > User Management > Manage Users**, or, when e-mail (PHPMailer) is set up, they use **Forgot pwd?** on the login page.
- Plugins and themes downloaded from the Organizr marketplace are not supported. The marketplaces and the in-app updater are gone; update by pulling a new image.

## Run without Docker

You need PHP 8.5 with the `pdo_sqlite`, `sqlite3`, `curl`, `zip`, `ldap`, `mbstring` and `openssl` extensions, a web server
(Apache with `mod_rewrite`, or Nginx), Composer and Node.js.

In a terminal, in the repository folder:

```bash
composer install --no-dev --working-dir=api
npm ci && npm run build
```

`npm run build` copies the frontend libraries to `assets/vendor` and creates the minified CSS/JS.
Point the web server at the repository folder and make the `data` folder writable for the web server user.
Run `php cron.php` every minute (for example with cron) for scheduled jobs such as backups.

`/robots.txt`, `/sitemap.xml` and `/.well-known/security.txt` are made by Londerland. With Apache, add these lines inside the `<Directory>` block of
the Londerland folder in the site's configuration (the Docker image already has them); with Nginx, add the `rewrite`
line to the `server` block:

```apache
RewriteEngine On
RewriteRule ^(robots\.txt|sitemap\.xml|security\.txt|\.well-known/security\.txt)$ api/v2/index.php [L]
```

```nginx
rewrite ^/(robots\.txt|sitemap\.xml|security\.txt|\.well-known/security\.txt)$ /api/v2/index.php last;
```

**Block the private files as well**: the `data` folder holds the database, settings, logs and backups. Only its images, themes and
plugins may be reachable. In the same places as above:

```apache
RewriteRule ^data/(?!(userTabs|favicon|themes|plugins)/) - [F,L]
RewriteRule ^data/(userTabs|favicon|themes)/.*\.(php[0-9]?|phtml|phar)$ - [F,L,NC]
RewriteRule ^(\.git|\.github|api/vendor|node_modules|docker|scripts)(/|$) - [F,L]
RewriteRule ^(api/)?(composer|package|package-lock)\.(json|lock)$ - [F,L]
```

```nginx
# above the block that runs PHP files
location ~ ^/data/(?!(userTabs|favicon|themes|plugins)/) { return 403; }
location ~* ^/data/(userTabs|favicon|themes)/.*\.(php[0-9]?|phtml|phar)$ { return 403; }
location ~ ^/(\.git|\.github|api/vendor|node_modules|docker|scripts)(/|$) { return 403; }
location ~ ^/(api/)?(composer|package|package-lock)\.(json|lock)$ { return 403; }
```

Then check it: `https://your-site/data/config/config.php` has to answer **403 Forbidden**. The setup code of the wizard is in the
error log of the web server.

## Website: announcement and SEO

In Londerland, open **Settings > Customize > Website**. It has two parts; click **Save** after a change.

**Announcement** puts a coloured bar with a message under the top bar.

- **Show the announcement** switches it on. **Visitors can close it**: a closed bar stays closed in that browser until you change the message.
- **Message**: plain text. `**text**` makes text bold, `[text](https://address)` makes a link, and addresses starting with `https://` become links by themselves.
- **Colour**, **Shown to** (empty = everyone, guests included), and optional **Show from** / **Show until** times in the container's time zone (`TZ`).
- Without an announcement to show, nothing extra is sent to the browser, so it costs no loading time.

**SEO & Sharing** sets what search engines and link previews (chat apps, social media) see.

- **Public address of the site** (for example `https://example.com/`): used for the canonical link, `og:url` and the sitemap.
- **Search engines**: allow the site in search results, or keep it out (robots meta tag, `X-Robots-Tag` header and robots.txt).
- **Author**, **Link preview image** (1200 x 630 pixels works everywhere), preview size and an X / Twitter account.
- Verification codes for **Google Search Console** and **Bing Webmaster Tools** (only the code from `content="..."`).
- **Structured data (JSON-LD)** and **sitemap.xml** (served at `/sitemap.xml`).
- **Own robots.txt**: leave empty for a generated one, served at `/robots.txt`.
- **Own security.txt** ([RFC 9116](https://www.rfc-editor.org/rfc/rfc9116)): how security researchers can reach you, served at `/.well-known/security.txt` (and `/security.txt`). It needs at least a `Contact:` and an `Expires:` line; [securitytxt.org](https://securitytxt.org/) can make one. Leave empty to serve none.

## Pages

In Londerland, open **Settings > Tab Editor > Pages** and click **New page**. Give it a title, choose who sees it (that
group and all higher groups; **Guest** = everyone) and write the text. The preview next to it shows what visitors get.
**Save** also adds the tab that shows the page; reload Londerland (F5) to see it in the menu.

- The text is [Markdown](https://commonmark.org/help/), with tables. The buttons above the text put in headings, links, pictures, lists and more.
- **Pictures**: upload them under **Settings > Image Manager** and use `![description](data/userTabs/name.png)`.
- **Links to another tab**: `[About us](#About-us)`, the name of the tab with dashes for spaces.
- Icon, place in the menu, group and on/off are set on the page's tab, under **Settings > Tab Editor > Tabs**. A page whose tab
  is off, or belongs to a higher group, cannot be read by others, also not through its address.
- HTML in a page is shown as text and never run, and links can only go to web, e-mail and phone addresses or parts of your
  own site, so a text copied from elsewhere cannot bring a script along.
- Deleting a page also deletes its tab.

## Light and dark

In Londerland, open **Settings > Customize > Appearance > Colors & Themes**:

- **Style** has **Follow the device (light or dark)** next to Light and Dark. The site then changes along with the visitor's device.
- **Theme for Light** and **Theme for Dark** are used when someone sees the style your **Theme** is not made for.
- **Visitors Can Choose Light or Dark** (on by default) adds four buttons to the user menu (top right): light, dark,
  follow the device, and the site's own style. The command palette (Ctrl+K) has them too, under "style".

The choice is kept in a cookie in that browser (`londerland_style`, holding only `light`, `dark` or `auto`), and only after
someone chooses. Your own colours (nav bar, side bar, buttons) are used in both styles.

## Visitor statistics

In Londerland, open **Settings > System Settings > Visitors**, switch on **Keep visitor statistics** and click **Save**.
The page shows visits and visitors per day, the most opened tabs, the sites visitors came from, devices and browsers.

- Only counts per day are kept, on your own server. No cookies are set and no addresses are stored. To count someone once a
  day, their address and browser become a code with a random key; the key and the codes are deleted the next day.
- Someone who comes back another day is counted again, so "visitors" over a month is the total of the days.
- Of the site a visitor came from only its name is kept (`google.com`), not the page.
- Browsers that send *Do Not Track* or *Global Privacy Control*, and known bots, are not counted. Admins are not counted unless you switch that on.
- **Behind a reverse proxy**, set `LONDERLAND_TRUSTED_PROXIES` ([see Settings](#settings)): otherwise all visitors seem to come from the
  proxy's address, and people with the same browser count as one visitor. One address can add at most 500 visitors a day.

## Command palette

Press **Ctrl+K** (**Cmd+K** on a Mac) anywhere in Londerland, or click the magnifying glass in the top bar, and type:

- your **tabs** (Enter opens it, **Shift+Enter** opens it in a new browser tab),
- **bookmarks** of your group (when the Bookmarks plugin is on),
- **actions**: reload or close the open tab, full screen, account settings, My Stats, lock screen, log out,
- **settings pages** (admins), for example "website", "users" or "audit".

Use the arrow keys and Enter, or click. What you picked recently is at the top. The palette is only downloaded the first
time you open it, so it adds nothing to the normal loading time. Inside a tab that shows another website, click Londerland's
top bar first: keys pressed inside another site stay in that site.

## Easter eggs

Londerland hides a few surprises. Try **↑ ↑ ↓ ↓ ← → ← → B A** on your keyboard (not while typing in a field), click
the logo ten times, or open the browser console (F12) for a hint. Some words typed anywhere on the page and some phrases
in the command palette (Ctrl+K, which also works on phones and tablets) do something too. The rest is up to you to find.

- With the **Achievements** plugin on, every egg found is a secret badge, and finding eight of them gives one more.
- To switch the effects off, open **Settings > Customize > Appearance > Options**, turn off **Show Easter Eggs** and click
  **Save**. The badges can still be earned then.
- The eggs are only downloaded the first time one is found, so they add nothing to the normal loading time.
  Visitors whose device asks for less motion do not get the spinning effect.

## Audit Log

In Londerland, open **Settings > System Settings > Audit Log** (admins only; co-admins do not see it). It lists who did
what and when, with their IP address:

- sign-ins, failed sign-ins, wrong two-factor codes, lock-outs and sign-outs,
- changed settings (only the names of the settings, never their values, which can be passwords or API keys),
- added, changed, sorted and deleted tabs, categories, users and groups, locked and unlocked users, passwords reset by e-mail,
- plugins switched on or off, uploaded and deleted images, created and deleted backups, imported bookmarks, reset achievements
  and chat links stopped by an admin.

Search and filter by type at the top, page through older entries, **Export CSV** to download them, or **Clear** the log.
Choose how many days entries are kept (365 by default, 0 = forever) or switch the log off.

## AI Chat

Londerland has a built-in AI chat for logged in users. It works with any server that speaks the OpenAI API (`/v1/chat/completions`):
OpenAI, Anthropic's OpenAI-compatible endpoint, Ollama, LM Studio, LiteLLM, OpenRouter, vLLM, LocalAI and others.

**Setting it up (as admin):**

1. In Londerland, open **Settings > Plugins > Inactive** and enable **AI Chat**.
2. Open **Settings > Plugins > Active**, click the settings icon of **AI Chat** and fill in:
   - **Groups:** switch AI Chat on or off per group (guests never get it), and optionally limit the models a group may use
     (comma separated, `*` works as a wildcard; empty = every allowed model).
   - **Connection:** the API Base URL up to and including `/v1` (for example `https://api.openai.com/v1`, `https://api.anthropic.com/v1/` or `http://ollama:11434/v1`) and the API key (leave it empty for servers without one).
   - **Models:** the default model, and optionally which models users may pick (`*` works as a wildcard) or extra model IDs the server does not list.
   - **Chat:** a system prompt, temperature, answer length, how many earlier messages are sent along (and whether the dropped ones are summarized), and whether chats get a name automatically.
     **Delete Chats After** removes chats nobody wrote in for that many days (0 = never). Users can mark a chat as **Keep** to save it permanently.
     The check runs every hour through `cron.php` (the Docker image runs it by itself) and whenever a user opens the chat list.
   - **Web Search (optional):** a provider (SearXNG, Brave, Tavily or DuckDuckGo) with its address or API key. SearXNG needs `json` in `search: formats` in its `settings.yml`. Optionally let tool-calling models search and read pages by themselves; **Tool Steps per Answer** (default 6) is how often they may do that before they have to answer. **Reader for JavaScript Pages** lets the chat read pages that only fill in with JavaScript ([details below](#pages-that-need-javascript)).
   - **Images (optional):** turn on image generation through an OpenAI-compatible `/images/generations` endpoint (for example `https://api.openai.com/v1` with `gpt-image-1`). Leave URL and key empty to use the chat server. Claude cannot create images, so use a different server here when chatting with Claude. Optionally let tool-calling models create images by themselves.
   - **Uploads:** whether users may add images and files, the size limit, and how large and how many earlier images are sent along.
   - **Sharing (optional, off by default):** **Allow public links** lets users make a read-only link to one of their chats,
     and **Groups that may share** limits who may (empty = every group with AI Chat). **Shared chats** lists every link
     with its views, and **Stop** turns one off.
   - **Tools (MCP) (optional):** let the AI use tools of your own servers ([details below](#tools-mcp)).
   - **Voice (optional):** dictating questions and reading answers aloud ([details below](#voice)).
   - **Chat Button:** a short name under "AI" on the chat button and its colour.
   - **Usage Limits (optional, [OmniRoute](https://github.com/diegosouzapw/OmniRoute) only):** show the used percentage of each OmniRoute connection (for example the 5 hour and weekly limits of Claude Code) to admins or to everyone. In the OmniRoute dashboard, under **API Manager**, open the API key Londerland uses and turn on **Own Cost and Token Usage** and **Shared Account Quota** (under Self-Service Visibility). A key with the `manage` scope also works and shows the connection names. Fill in the OmniRoute address only if the API Base URL is not OmniRoute (for example `http://omniroute:20128`), and `claude` under Providers to Show to list only Claude connections (add `codex` for ChatGPT/Codex subscriptions). The chat shows the limits of the provider behind the selected model first; OpenAI API keys are paid per use and have no such limits.
3. Click **Save**, then **Test (save first)** to check the connection and see the available models. **Test Search** checks the search provider and **Test Page Reader** the reader for JavaScript pages.

### Pages that need JavaScript

The chat reads a web page by downloading it, which does not run the page's JavaScript. Many sites (web apps, build
planners, shops, social media) send an almost empty page that only fills in with JavaScript, so the chat finds nothing
there or gets an error. A **Reader for JavaScript Pages** opens such pages in a real browser that runs their scripts.
The chat still downloads every page the normal way first and only uses the reader when a page has (almost) no text,
asks for JavaScript or gives an error, so ordinary pages stay just as fast.

**Option 1: Browserless (on your own server, nothing leaves your network).** Browserless is a headless Chrome in a container.

1. On your Docker host, add it to the `docker-compose.yml` that runs Londerland (under `services:`, next to `londerland:`),
   with a long random token of your own instead of `change-me`:

   ```yaml
     browserless:
       image: ghcr.io/browserless/chromium:latest
       container_name: browserless
       environment:
         - TOKEN=change-me
         - CONCURRENT=2
         - TIMEOUT=60000
       restart: unless-stopped
   ```

   No `ports:` are needed: Londerland reaches it over the Compose network as `http://browserless:3000`.
   Start it in the same folder with `docker compose up -d`. (The example [`docker-compose.yml`](docker-compose.yml)
   has the same lines, commented out.)

   **With `docker run` instead of Compose**, the two containers need a shared network so Londerland can find
   `browserless` by name. In a terminal on your Docker host:

   ```bash
   docker network create londerland
   docker run -d --name browserless --network londerland \
     -e TOKEN=change-me -e CONCURRENT=2 -e TIMEOUT=60000 \
     --restart unless-stopped ghcr.io/browserless/chromium:latest
   docker network connect londerland londerland
   ```

   The last line adds the running Londerland container to that network. Also add `--network londerland \` to your
   Londerland `docker run` command (see [`docker-run.sh`](docker-run.sh)), so the container is on it again after an update.
2. In Londerland, open **Settings > Plugins > Active**, click the settings icon of **AI Chat** and open **Web Search**:
   set **Reader for JavaScript Pages** to **Browserless**, **Reader URL** to `http://browserless:3000` and
   **Reader Token / API Key** to the token from step 1.
3. Click **Save**, then **Test Page Reader**. It reads a test page that is built with JavaScript and says how much text it found.

**Option 2: Jina Reader (online service, no setup).** In the same place choose **Jina Reader**, leave **Reader URL**
empty and click **Save** and **Test Page Reader**. Without an API key Jina allows only a few pages per minute; a free key
from [jina.ai](https://jina.ai/reader/) in **Reader Token / API Key** raises that. Jina receives the addresses of the
pages it reads, so use Browserless for pages that should stay private.

Notes:

- **Model May Use the Web by Itself** must be on, and users must have the **Web** button on in the chat box.
- With **Allow Reading Local Addresses** off, local and private addresses are never handed to the reader, and Browserless
  is told not to open addresses such as `192.168.x.x`, `10.x.x.x`, `172.16-31.x.x` and `localhost` while it loads a page
  (for example after a redirect). A public host name that points to a private address is not caught by that, so keep
  Browserless on a network where it cannot reach services that chat users may not see.
- Pages behind a login (your accounts on other sites) stay unreadable: the reader has no cookies of yours.

**Using it:** logged in users get a large **AI** chat bubble in the bottom right corner of every Londerland page. The chat offers:

- Answers that appear while they are written, with a stop button.
- Markdown with highlighted code blocks.
- A model picker per chat, and a star to make the current model your default.
- Image uploads for vision models, plus text, code and PDF files, which are sent as text. Attach files with the paperclip button, by dragging them into the chat, or by pasting.
- Chat history with search, pin, rename, export (Markdown or JSON), delete and delete all.
- Folders in the chat history: create, rename and delete them (their chats stay), and move chats in with drag and drop or **Move to folder**.
- **Keep permanently** per chat when the admin set a retention period. A chat moved into a folder is kept automatically.
- Editing a question, answering again, and copying. When the AI fails or gives an empty answer, the chat asks once more by itself; if that fails too, the error stays in the chat with an **Answer again** button, and the unanswered question is not sent along with your next one.
- Personal instructions sent with every chat.
- **Privacy** button (shield): passwords, keys, addresses and names are hidden from the AI, see [Privacy mode](#privacy-mode).
- **Continue in a new chat from here** (the fork under a message): makes a new chat with everything up to that message, to
  try another direction. The original chat stays as it is.
- **Microphone** in the message box and **Read aloud** under an answer, see [Voice](#voice).
- **Tools** button: the AI may use the tool servers the admin added, see [Tools (MCP)](#tools-mcp).
- Usage limits of the OmniRoute connections under **Settings**, with a bar per limit and when it resets (if the admin turned this on).
- A "Thinking" section for reasoning models.
- **Search** button (globe): the web is searched first. The answer cites its sources as clickable [1], [2] links, with a list of sources under it.
- **Image** button: your message becomes a picture, shown in the chat with a download button. "Answer again" creates a new version.
- A full-screen layout on phones (also when held sideways). On tablets the chat window replaces the chat bubble and moves above the on-screen keyboard.
- **Share** (in the chat's ⋮ menu, when the admin allows it): makes a link anyone can open without logging in. Choose how long
  it works (1 day to 1 year, or until you stop it), then copy it. The link shows the questions and answers as they are
  when you make it: no attached files or pictures, no custom instructions, no reasoning and not your name. **Update with
  new messages** makes a new link with the chat as it is now (the old link stops), and **Stop sharing** turns it off.
  Deleting the chat also stops the link. Search engines are asked not to index shared chats.

### Tools (MCP)

The AI can use tools of MCP servers (Model Context Protocol), for example for your notes, calendar or smart home. The model
must support tool calling, and the server must offer MCP over HTTP ("Streamable HTTP"). Londerland does not start
programs, so servers that only work as a local command (stdio) need a bridge that makes them available over HTTP.

**Setting it up (as admin):** in Londerland, open **Settings > Plugins > Active**, click the settings icon of **AI Chat**, open
**Tools (MCP)** and click **Manage tool servers**, then **Add a tool server**:

1. Fill in a name, the address (often ending in `/mcp`) and, if the server needs one, the token. Click **Save server**.
2. Click **Load tools**. Every tool starts as **Off**. Choose per tool **Ask first** or **Without asking**, and click **Save server** again.
3. Optionally tick the groups that may use the server. Users see a **Tools** button in the chat (after reloading) to turn tools off for themselves.

**How it stays safe:**

- With **Ask first**, the chat shows which tool the AI wants to use and exactly what it sends, and waits up to three minutes for
  **Allow once**, **Allow for this answer** or **Do not allow**. Without a click nothing is sent.
- Only choose **Without asking** for tools that change nothing and give away nothing private. A web page, file or tool answer
  the AI reads can hold text that tries to talk it into using a tool.
- When a server changes the description or parameters of a tool, **Load tools** switches that tool off until you look at it again.
  Between those moments the AI keeps the description you approved.
- In privacy mode a server gets placeholders, unless you tick **May have the real values in privacy mode**.
- Tokens are stored encrypted, are never shown again, and are cleared when you change the address. Redirects are not followed.
- Every tool call is in the audit log (who, which tool, allowed or not; not what was sent), and under the answer in the chat.

### Voice

In the AI Chat settings, under **Voice**:

- **Dictate Questions** (off by default) adds a microphone to the message box. What you say is put in the box, so you can correct it before sending.
  **By the browser** needs no setup, but browsers may send the sound to their maker, and Firefox cannot do it.
  **By the voice server** uses an OpenAI-compatible server (`/audio/transcriptions`), such as OpenAI or
  [Speaches](https://github.com/speaches-ai/speaches) on your own server. Recordings are passed on and not stored by Londerland.
- **Read Answers Aloud** adds a speaker under answers. **With the voices of the device** (the default) only uses voices installed on the
  device, so the text goes nowhere. **By the voice server** uses `/audio/speech`.
- The microphone only works when Londerland is opened over **https**.
- **Privacy mode:** nothing can be hidden in sound. In chats with privacy mode on, dictating is off and answers are read by the device's
  own voices, unless you turn on **Use the Voice Server in Privacy Mode** (only for a server of your own).
- The chat server's API key is never sent to another voice server.

### Privacy mode

With privacy mode on, AI Chat replaces private values by placeholders before anything leaves your server, and puts the
real values back in the answer. You write `DB_PASSWORD=hunter22 on 192.168.1.20`, the AI gets
`DB_PASSWORD=SECRET_k7q2m9 on 192.168.204.20`, and you read the real password and address in its answer.

| Hidden | Details |
|---|---|
| Passwords, API keys, tokens, private keys | Known key formats, and values next to a name such as `password`, `token` or `api_key` in `.env`, YAML, JSON, XML, URLs and commands. A password found once is hidden everywhere in the chat |
| What Londerland knows | Usernames of its accounts (of 4 letters or more; shorter ones only where they are used as a login), the domain you open Londerland with (and its subdomains), internal host names of your tabs (`nas.lan`), saved passwords and keys, and your own public IP addresses |
| Usernames, where they are used as a login | After a word such as `username`, `user=` or `login:`, and in `ssh jan@nas`, `/home/jan`, `C:\Users\jan`, `https://jan:...@host` and similar. `jan 2026` stays as it is. Standard accounts such as `admin`, `root` and `postgres` stay readable |
| Addresses and numbers | Private IPv4 and IPv6 addresses, MAC addresses (the manufacturer part stays), email addresses, IBANs and card numbers |
| Your own words | Names, a street, other domains: **Always hide** |

Fake IP addresses keep the structure of your network: devices in the same subnet stay together and `.1` is still `.1`.

**Turning it on**

- For everyone: in Londerland, open **Settings > Plugins > Active**, click the settings icon of **AI Chat**, open
  **Privacy** and turn on **Privacy Mode On by Default** (off after installing). Here you can also list models that may see
  the real values, such as models on your own server, and words to always or never hide.
- For yourself: in the chat window, open **Settings** and choose **Privacy mode for new chats**.
- Per chat: the **Privacy** button (shield) in the chat box turns it on or off, whatever the default is. Turning it off
  in a chat with messages asks first, because those go along with the real values from then on.

**What the AI sees** in the chat's ⋮ menu, or a click on "values hidden from the AI here" under an answer, shows the
conversation exactly as it is sent. The number counts that question (with its files) and answer, not the whole chat.

Good to know:

- It hides what it recognises. "My neighbour Peter is ill" is sent as it is, unless Peter is under **Always hide**. Phone
  numbers are not recognised, and text visible in a picture cannot be hidden. Only a model on your own server keeps
  everything at home.
- A username found as a login is hidden everywhere in the AI's own earlier answers, but in your messages only where it is a
  login: in "why can't jan log in?" the AI does see `jan`. Put it under **Always hide** to hide it everywhere.
- Chats are stored with the real values, and shared links and exports show them.
- Web searches leave the private values out. When the AI opens a web page, a real value is only filled in for the host name
  (your own domain or address), or when you typed that exact address yourself, so a web page cannot trick the AI into
  giving away a password.
- When something cannot be processed, the question is not sent.

With privacy mode on or off, your username is not sent along, and the location, camera and other hidden details are
removed from pictures (JPEG, PNG and WebP).

The API key stays on the Londerland server and is never sent to browsers. Chats and uploads are stored per user
(uploads in `data/aichat`, readable only through Londerland's API).

## Achievements and My Stats

Logged in users collect badges by using Londerland, and see statistics about their own account.

**Setting it up (as admin):** in Londerland, open **Settings > Plugins > Inactive** and enable **Achievements**.
Then open **Settings > Plugins > Active** and click its settings icon to choose:

- **Options:** which groups collect badges (guests have no account, so they never do), **XP, levels and daily quests**
  (on by default), whether a message pops up when a badge is unlocked, a quest is done or a level is reached, whether
  My Stats shows a leaderboard (top 10 by XP, or by badges while XP is off), and badges to switch off.
- **Users:** the level, XP, badges, active days and opened tabs of each user, and a button that resets everything.

**Using it:** open the user menu (your name, top right) and click **My Stats**. The page shows:

- Account: account age, sign-in method (standard or OpenID Connect, with or without two-factor), signed-in devices, previous visit.
- Activity: visits, active days, current and best streak (days in a row), tabs opened, different tabs, AI chats and messages (when AI Chat is enabled).
- Charts of when you use Londerland (hour of the day, day of the week) and your most opened tabs.
- Your **level** and title (from Intern and Sysadmin up to Root and Uptime Legend) with a bar showing the XP to the next level.
- **Daily quests**: three small tasks that change every day at midnight (your own time), for example "Open 3 different
  tabs", "Use split view once" or "Open the command palette twice". Each gives XP, and finishing all three gives a bonus.
- All badges with their progress and XP, for example Uptime 99.9% (30 active days), Port Scanner (5 different tabs),
  Night Shift (a visit after midnight), Thank Your Sysadmin (SysAdmin Day), Perfect Day (all quests in one day) and a few secret ones.

XP comes from badges (50, more for secret and long-term ones), from the first visit of every day (10, plus 2 for every
day of your streak, up to 30) and from daily quests. Accounts that had badges before XP existed start with the XP of
their badges and active days.

The browser only reports small events (a visit, a tab that was opened); counting and unlocking happens on the server, per user.

## Bookmarks

A page with your favourite links, sorted into categories, with an icon and colours per link and a search box.

**Setting it up (as admin):** in Londerland, open **Settings > Plugins > Inactive** and enable **Bookmarks**.
Then open **Settings > Plugins > Active**, click its settings icon and click **Set up**: this creates the **Bookmarks** tab
and a first category. Reload Londerland (F5) to see the tab. Under **Options** you choose whether links open in a new
browser tab, whether there is a search box, and the layout (tiles, a list with the addresses, or small tiles).

**Adding and changing bookmarks (as admin):** open the **Bookmarks** tab and click **Edit** at the top. Then:

- **+ Category** adds a category; the pencil next to a category renames it or makes it the default category.
- **+** next to a category adds a bookmark: name, address, category, the group that sees it (and all higher groups),
  an icon (search Londerland's icons or images, or type an image address), colours, and on/off.
- Click a bookmark to change or delete it, and drag bookmarks (also to another category) or categories to sort them.
- Click **Done** when you are finished.

**Importing bookmarks from your browser (as admin):** first export them from the browser, which gives an `.html` file:
Chrome and Edge: Bookmarks manager (Ctrl+Shift+O) > ⋮ > **Export bookmarks**; Firefox: Bookmarks > Manage bookmarks
(Ctrl+Shift+O) > Import and Backup > **Export Bookmarks to HTML**; Safari: File > **Export Bookmarks**. Then open the
**Bookmarks** tab, click **Edit** and **Import**, choose the file and:

- **Visible for**: the group that sees the imported bookmarks (and all higher groups).
- **Categories**: one category per browser folder (folders with the same name as an existing category go into it), or all in one category.
- **Skip links that are already a bookmark** (on by default). `javascript:` and `data:` links are always skipped.

**Exporting:** the **Export** button downloads the bookmarks you can see as an `.html` file (admins get all of them, one
folder per category) that every browser can import.

**Using it:** everyone who may open the Bookmarks tab sees the bookmarks of their group. Type in the search box to
filter (press `/` to jump there, Enter opens the first result), and click a category name to fold it away.

Bookmarks from the earlier Bookmark plugin are kept: it uses the same database tables and the same tab address.

## License

Londerland is free software under the [GNU General Public License v3.0](LICENSE).

It is a modified version of Organizr (GPL-3.0), renamed and changed in 2026:
new Docker image, frontend libraries, AI Chat, non-root container support, and removal of the marketplaces, updater and
donation features. The original copyright notices are kept as the license requires.
