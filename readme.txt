=== Cowboy MCP - Free MCP Server with Undo for Claude & ChatGPT ===
Contributors: februality
Donate link: https://cowboymcp.com/tip
Tags: mcp, mcp-server, model-context-protocol, claude, ai-agent
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 1.7.12
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connect Claude, ChatGPT, Gemini, Cursor & any AI agent to your site. Free, secure WordPress MCP server (Model Context Protocol). Undo any change.

== Description ==

Cowboy MCP connects your WordPress site to Claude, ChatGPT, Cursor, Gemini or any other AI agent, so your AI assistant can run the site for you - and you can undo anything it changed. It is a free, open-source, secure **WordPress MCP server** (Model Context Protocol) that runs inside your own site, no account needed.

**Stop clicking around wp-admin. Just tell your AI what you want.**

https://www.youtube.com/watch?v=poFkhBgzq-s

* 💬 **Do everything by chat** - create and edit posts and pages, run your WooCommerce shop, manage users and menus, tidy the media library, change settings, and fix errors.
* ↩️ **Undo any change** - a per-change undo journal and one-click database checkpoints let you roll back a single edit or the entire site.
* 🔄 **Updates plugins & themes safely** - backup and checkpoint first, then a home page check that restores the old version if it fails. One-command undo later.
* 🛡️ **Secure by default** - safe mode confirms before anything destructive, you can preview any change before it runs, every key can be scoped to read-only, and every action is written to an audit log.
* 🆓 **Free and open source** - every tool included, with deep WooCommerce, Gutenberg, ACF, Elementor, Beaver Builder, SiteOrigin, Polylang, Site Kit, Wordfence and SEO support. No credits, no usage meter.
* 🔒 **Your data stays yours** - self-hosted, no accounts, no phone-home. Your agent connects directly to your site; nothing leaves your server.
* 🔌 **One-click sign-in** - Claude, ChatGPT, Gemini, Grok, Perplexity, Muse, Cursor, VS Code, Claude Code, Codex, n8n, OpenClaw, Hermes Agent, Kimi Code and MiniMax Code connect through your browser; no API key to paste. About two minutes, on a live site or a local one.

> "More access than any other MCP offers, easy to use, LOVE the change journal and the checkpoints - safe if you break something, without having to run back ups on the host or yet another plugin." - a WordPress.org reviewer

Just ask - "publish these three drafts," "why is the checkout page 500-ing," "bump every Summer Sale price 20%," "clear the cache and re-check site health" - and your agent gets it done. Most WordPress AI plugins let an assistant write blog posts; Cowboy MCP lets your agent actually *run the site*.

Try it first: click **Live Preview** above for a throwaway site with Cowboy MCP active.

= What is a WordPress MCP server? =

MCP (Model Context Protocol) is the open standard AI assistants use to work with other software. A WordPress MCP server gives Claude, ChatGPT or any MCP-capable agent a set of typed, permission-checked actions on your site - publish a post, update a product, fix an error - instead of you copy-pasting between a chat window and wp-admin.

= What you can do with it =

* **Manage content by chat** - draft, edit, schedule, and publish posts and pages; upload media; sort categories and tags; build navigation menus.
* **Edit pages block by block** - your agent reads any page as a Gutenberg block tree and makes surgical edits: update a heading, move a section, swap a pattern. On Elementor pages it changes texts, links and images element by element; on block themes it can edit Site Editor templates and global styles too - all undoable.
* **Run the back office** - add and edit users, change roles, and fix every image missing alt text.
* **Run your store** - update WooCommerce products, prices, orders, refunds, coupons and inventory; pull sales reports.
* **Fix things that break** - read error logs, find out why emails aren't arriving, test HTTP requests, inspect hooks and REST routes, check transients and rewrite rules, and repair database tables.
* **Do the developer stuff** - run WP-CLI commands and edit files in `wp-content`.
* **Vibe code your site** - describe the theme tweak or feature you want; your agent writes the code, checks the error log and fixes what it broke.
* **Keep SEO tidy** - read, write and audit Yoast SEO, Rank Math, All in One SEO or SEOPress meta across the site.
* **Read your Google reports** - Google Analytics, Search Console and PageSpeed through Google's Site Kit plugin, read-only: find pages that get few clicks and rewrite their titles.
* **Translate your site** - with Polylang: find what is untranslated, create linked draft translations of posts and pages, and translate categories, tags, the site title and classic widget texts.
* **Read form entries** - see what visitors sent through your forms, with optional masking of personal details.
* **Run your events** - create and edit The Events Calendar events, venues and organizers; with Events Calendar Pro, manage recurring series and cancel single dates.
* **Plug into the WordPress Abilities API** - every tool is also a `cowboy-mcp/*` ability, with safe mode, the audit log and undo still in front, and abilities other plugins register become tools for your agent.

= Tool coverage =

Up to 234 tools. The core set is always on; integrations light up automatically when their plugin is active. Your agent sees two gateway tools (`cowboy_discover` and `cowboy_run`) and finds the rest on demand, so a big toolset never crowds its context.

* **Content** - posts, pages and custom post types (5) · taxonomies (4) · comments (4) · media (4) · menus (6) · options (1) · revisions: list, diff and restore (3)
* **Gutenberg MCP** - block tree read/edit with path addressing, block types, patterns, Site Editor templates and template parts, global styles, navigations (15; 8 on classic themes)
* **Site administration** - users and roles (5) · plugins (6) · themes (5) · files in wp-content (4) · database health and repair (5) · WP-CLI, site info, server details and search-replace (4) · site health (1)
* **Diagnostics** - error log, HTTP and email tests, hooks, transients, REST routes, thumbnails, rewrite rules, snapshot, Connection Doctor (10)
* **Safety** - list changes, undo a change, create/list/restore/delete database checkpoints (6) · batch execution and audit-log retrieval (2)
* **WooCommerce MCP** - products and variations, orders and refunds, customers, coupons, tax and shipping settings, reports (40)
* **Wordfence** - scans, blocks, firewall, live traffic, activity, settings (17)
* **ACF MCP** - field groups, fields, values, repeaters (9)
* **Elementor MCP** - templates, reading and editing page layouts, global styles, widgets (8)
* **Oxygen Classic** - layouts, global styles (5)
* **Beaver Builder** - builder pages, layouts, modules, global settings (7)
* **SiteOrigin Page Builder** - layouts, row and widget edits, prebuilt layouts, widgets, settings, Widgets Bundle activation (12)
* **Events** - The Events Calendar events, venues, organizers (11) plus Events Calendar Pro recurrence and occurrences (2)
* **SEO MCP** - Yoast SEO, Rank Math, All in One SEO and SEOPress meta read/write/audit (4)
* **Google Site Kit** - Search Console performance, Google Analytics 4 reports, PageSpeed tests, connection status; read-only (4)
* **Polylang** - languages, untranslated content, creating and linking translations, site texts (8)
* **Cache** - 21 page caches, proxies and CDNs: WP Rocket, LiteSpeed Cache, W3 Total Cache, Cloudflare and more (4)
* **Forms** - entries from Contact Form 7 + Flamingo, Gravity Forms, Fluent Forms, Ninja Forms; WPForms forms (3)
* **Email** - mail settings, failures and the mail log: WP Mail SMTP, Easy WP SMTP, FluentSMTP, Post SMTP (2)
* **Redirects** - Redirection rules, URL check, 404 log (6)

Most other page builders work too, through the post content and meta tools. Plus 17 read-only MCP resources, 4 resource templates and 8 guided workflow prompts.

= One-click sign-in for every app =

Every app sends you to a sign-in page on your own site: the cloud apps and IDEs with one button, the terminal tools with one command. The consent screen names the app and lets you grant full access, read-only or drafts only; nothing is granted until you click **Approve**. Keys remain for scripts and CI.

= Connect Claude Code to WordPress =

Two lines, ready to copy on the Connections tab:

    claude mcp add -s user --transport http your-site https://yoursite.com/wp-json/cowboy-mcp/v1/endpoint
    claude mcp login your-site

= Connect Claude to WordPress (claude.ai and Claude Desktop) =

No terminal: click **Add to Claude** on the Connections tab and approve the sign-in on your own site. Needs a public HTTPS site.

= Connect ChatGPT to WordPress =

ChatGPT connects with the same one-click sign-in on the web, from a Business, Enterprise or Edu workspace (personal Plus accounts may work too); it needs a public HTTPS site.

1. On the Connections tab, copy your connection link and click **Open ChatGPT**.
2. In ChatGPT, go to **Plugins → Add → Add custom MCP server**, paste the link as the Server URL, keep **OAuth** and click **Create as a plugin**.
3. Approve the sign-in on your site, install the plugin, then pick it from the **+** menu in a chat.

= Connect Perplexity, Grok and Gemini =

Perplexity (Pro, Max or Enterprise), Grok (free plan works) and the Gemini app (personal US Google account) each add a custom MCP server by URL: copy your connection link from the app's panel, click **Open**, paste it as the server URL and approve the sign-in. All three need a public HTTPS site.

= Connect Meta Muse =

Muse sets up from a pasted message: click **Copy message** on the Muse panel, send it in a new Muse chat, click **Connect** on the connector card and approve the sign-in on your site. Muse Code uses two commands: `muse mcp add` and `muse mcp login`. Behind Cloudflare, Muse needs one firewall rule; the panel spells it out.

= Connect n8n =

Add an **MCP Client Tool** node: Endpoint = your connection link, Server Transport = HTTP Streamable, Authentication = **MCP OAuth2** (n8n registers itself and opens the sign-in; first add your n8n host, such as yourname.app.n8n.cloud, under Settings → Connections → Additional allowed hosts) or **Bearer Auth** with an API key.

= Connect OpenClaw and Hermes Agent =

Both run from a chat, so the Connections tab gives you a message to paste: the agent adds the server to its config. Hermes then sends you a sign-in link; in OpenClaw you sign in from Settings → MCP.

= Connect Kimi Code, MiniMax Code and DeepSeek Harness =

Kimi Code and MiniMax Code sign in through your browser; DeepSeek Harness uses an API key. Using DeepSeek, Kimi, MiniMax, Qwen or GLM models in Claude Code, Codex, OpenCode, OpenClaw or Hermes Agent? Connect through that app's panel.

= Connect Cursor and VS Code =

Click **Add to Grok Build** (Cursor's new name) or **Install in VS Code** on the Connections tab, then sign in in your browser.

= Windsurf, Cline, Zed and other editors =

Add one block to your editor's MCP config, then restart the editor:

    {
      "mcpServers": {
        "your-site": {
          "url": "https://yoursite.com/wp-json/cowboy-mcp/v1/endpoint",
          "headers": { "Authorization": "Bearer YOUR_API_KEY" }
        }
      }
    }

Cline adds `"type": "streamableHttp"`; Zed takes `url` and `headers` under `context_servers`.

= Connect Codex CLI =

    codex mcp add your-site --url https://yoursite.com/wp-json/cowboy-mcp/v1/endpoint

Codex opens your browser to sign in; headless, add `--bearer-token-env-var COWBOY_MCP_API_KEY` and export your key.

= Connect Gemini CLI =

    gemini mcp add -s user -t http your-site https://yoursite.com/wp-json/cowboy-mcp/v1/endpoint

Start `gemini` and run `/mcp auth your-site` to sign in; headless, use an API key with `--header`.

= OpenCode and other MCP clients =

Cowboy MCP is a standard Streamable HTTP MCP server (JSON-RPC 2.0): point OpenCode, LibreChat or your own agent at `/wp-json/cowboy-mcp/v1/endpoint`. OpenCode signs in with OAuth; others send an `Authorization: Bearer` header.

= Local development sites =

Local, Studio, MAMP, DevKinsta, wp-env, Docker: terminal and IDE tools connect with no public URL; apps that can't sign in locally get a one-click API key.

= Secure by design: built for live sites =

* **Safe mode** (on by default) - destructive tools refuse to run until the agent confirms.
* **Dry run** - every non-read-only tool can report what would change without touching anything.
* **Per-change undo journal** - before-state snapshots; roll back one edit from the Activity tab or by asking your agent (seven days by default).
* **Database checkpoints** - one-click database snapshots, taken automatically before plugin and theme updates and mutating WP-CLI commands (tables only, not uploads or code).
* **Audit log** - every tool call, error and authentication event on the Logs tab; pruned after 30 days.
* **AI agent permissions** - each API key and OAuth connection can be full access, read-only, drafts only, or a custom list of tools.
* **Inert until you connect something** - the endpoint goes live on activation but refuses every request until you create an API key or approve an app; there is no default credential.
* **Hashed keys, rate limits, origin checks** - keys are shown once and stored as one-way hashes, requests are rate-limited per key, and unknown browser origins are rejected.
* **Guardrails you cannot talk your way past** - a denylist of sensitive options, dangerous SQL and WP-CLI commands, SSRF protection, file writes confined to `wp-content`, and last-administrator protection. Power mode lifts some for rare jobs; only a human can switch it on in wp-admin.
* **Connection Doctor** - a one-click self-test that names what blocks a connection (HTTPS, REST, OAuth, Cloudflare, firewalls, caching).

= How Cowboy MCP is different =

* **Direct connection, every tool free.** Cowboy MCP runs on your server, on any host: no account, credits or quota. GPL-licensed.
* **Typed tools with undo, not a PHP shell.** Tools that execute arbitrary PHP are built for development copies. Cowboy MCP gives the agent typed tools wrapped in safe mode, dry run, undo and checkpoints, so it can be trusted on the site that pays the bills ([compared with Novamira](https://cowboymcp.com/compare/cowboy-mcp-vs-novamira?utm_source=wporg&utm_medium=listing)).
* **A complete server today, wired into the official pieces.** The Abilities API and the official MCP adapter are a framework; Cowboy MCP is the turnkey server and bridges both ways on WordPress 6.9+. No Composer, Node.js or build step.

Guides and comparisons: [cowboymcp.com](https://cowboymcp.com/?utm_source=wporg&utm_medium=listing).

= External services =

Cowboy MCP sends no telemetry. It connects out only to WordPress.org for plugin and theme installs and updates, to addresses you ask your agent to reach, and, while an administrator approves a sign-in, to that app's site or hub.cowboymcp.com for a public description file (any https site, if you turn off the known-apps check). The FAQ lists them. Google reports come through Site Kit's own connection to Google.

= Support and reviews =

Questions and connection problems: post in the [support forum](https://wordpress.org/support/plugin/cowboy-mcp/) and paste the Connection Doctor report - topics are usually answered within a day. Bugs and feature requests: [GitHub issues](https://github.com/februality/cowboy-mcp/issues). If Cowboy MCP saves you time, a [review](https://wordpress.org/support/plugin/cowboy-mcp/reviews/#new-post) helps other site owners find it.

== Installation ==

1. Install and activate Cowboy MCP from the Plugins screen.
2. Go to **Settings > Cowboy MCP**, open the **Connections** tab, pick your app and click its button or copy its command; you then sign in through your browser.
3. Connect your agent and start giving it instructions.

**Claude Code:**

    claude mcp add -s user --transport http your-site https://yoursite.com/wp-json/cowboy-mcp/v1/endpoint
    claude mcp login your-site

Headless or CI? Click **Generate API key** on the Connections tab (it is shown once - copy it) and add `--header "Authorization: Bearer YOUR_API_KEY"` to the first line instead of running the second.

WordPress in a subfolder (or a subdirectory multisite subsite)? Run only the first line, then start `claude`, run `/mcp`, choose the server and pick **Authenticate**.

**Claude desktop / web (no terminal):** click **Add to Claude** on the Connections tab (Claude opens with your site already filled in; browser sign-in is switched on for you) and approve with one click. (Requires a public HTTPS site; on a local site use the `mcp-remote` bridge shown on the Connections tab.)

**Every other client:** the Connections tab shows a ready-to-copy setup for each, and [cowboymcp.com](https://cowboymcp.com/?utm_source=wporg&utm_medium=listing) has step-by-step guides.

== Frequently Asked Questions ==

= What is a WordPress MCP server? =

A plugin that lets AI assistants act on your site through the Model Context Protocol (MCP), the open standard Claude, ChatGPT, Cursor and other agents use to call external tools. Cowboy MCP turns your WordPress site into one of those tools, so your agent can publish, edit, update and fix things directly instead of telling you what to click.

= How do I connect ChatGPT to my WordPress site? =

Copy your connection link from the ChatGPT panel of the Connections tab in Cowboy MCP, then click **Open ChatGPT**. In ChatGPT on the web, go to **Plugins**, click **Add > Add custom MCP server**, paste the link as the Server URL, keep OAuth, acknowledge the risk warning and click **Create as a plugin**. Approve the sign-in on your site as an administrator, install the plugin, then pick it from the **+** menu in a chat (or type **@** and its name). It needs a Business, Enterprise or Edu workspace (where an admin grants the **Create plugins with MCPs** permission) and a public HTTPS site. A personal Plus account worked in our test in November 2026, but OpenAI does not list it, and the option can be missing.

= How do I connect Claude to my WordPress site? =

For the Claude desktop and web apps, click **Add to Claude** on the Connections tab and approve the one-click sign-in - no terminal needed. For Claude Code, run the two lines shown ready to copy on the Connections tab and sign in in your browser - no key to copy, and no switch to flip: Claude Code and Codex identify themselves with a Client ID Metadata Document (the current MCP standard). For headless or CI use, generate an API key there instead.

= Is it free? =

Yes. Every tool, every integration and every safety feature is in this free plugin, licensed GPL-2.0. Nothing is locked behind a paid plan. There is no credit system and no usage cap beyond the per-key rate limit you set yourself.

= Is it secure? Can the AI break my site? =

It is built so a mistake can be reversed. Keys are hashed and shown once, requests are rate-limited, destructive actions need confirmation, changes can be previewed with a dry run, and every action is written to an audit log. Content, options, users, media deletions, menus, terms, comments, WooCommerce objects, SEO meta, revisions, events, Gutenberg and Site Editor edits, Elementor, Oxygen Classic, Beaver Builder and SiteOrigin layouts, translations, redirects, search-replace runs and plugin or theme installs, updates and deletions are journaled and can be undone individually or as a batch - seven days by default - and database checkpoints roll every site table back to an earlier moment. Things with no inverse - a sent email, a cache flush, an arbitrary WP-CLI command, an outbound HTTP request - are recorded as not undoable rather than pretended otherwise; take a checkpoint first when you ask for those.

= Can I limit what an AI agent is allowed to do? =

Yes. Every API key and every OAuth connection carries a scope: full access, read-only, drafts only, or a custom list of allowed tools. A key gets its scope when it is created; a connection gets full, read-only or drafts only when you approve it, and a custom list later through **Edit access** in Connected apps. Drafts only lets the AI write drafts and upload images but never publish: an edit to a live post goes to a draft copy that you review and publish yourself. Safe mode adds confirmation for destructive tools on top, and the most powerful operations stay locked behind Power mode, which only an administrator can enable in wp-admin.

= What does "Mask personal details" cover? =

Form entries, email logs and Google reports. The switch is off by default; an administrator turns it on under Settings > Cowboy MCP > Settings, and agents cannot change it. While it is on, agents see email addresses, phone numbers, names, street addresses and IP addresses hidden or partly hidden in form entries and email logs: `j***@gmail.com`, `*******89`, `J. S.`, `[hidden]`. Uploaded files keep their name and type but not their link. Searches still run on the stored values, so an agent can find an entry by a known email address. In Google reports (Site Kit), and in site texts listed for translation, only email addresses and phone numbers are masked: in reports, that covers search queries, page addresses, page titles and the names of events, campaigns and sources. The post tools refuse Flamingo messages and contacts and Ninja Forms entries and point the agent to the form tools instead, and the change history hides them too. Password fields, SMTP passwords, API keys and email bodies (including Post SMTP's older sent-mail records) are never shown, switch on or off.

It does not cover WP-CLI (`wp_cli`), file reads, the database tools, comments, users or WooCommerce. An agent that can use those can still reach personal data; to keep it away, give the connection a custom list of tools without them.

Known limits:

* Inside free text such as messages and subjects, email addresses and phone numbers are found by their shape, so this is best-effort. Names and street addresses in free text are not detected. Phone numbers stay readable when their digits are separated by commas or letters, by full-width or CJK dashes and brackets, or come straight after an "@"; two times joined by a colon (`12:30:45:12:34`) stay readable too. A long number that spans two masked blocks can show up to 4 digits.
* Because searches run on the stored values, an agent can confirm a guessed email address or phone number from the number of matches, in form entries and in the change history.
* In a Fluent Forms repeater whose saved rows were edited by hand, a cell can come back under the wrong column and be masked by that column's type.

= Do I need to be a developer? =

No. Publishing content and running your store work through plain conversation. The developer tools (WP-CLI, files, database) are there when you want them; with safe mode on, WP-CLI, deletions, search-replace and plugin or theme changes wait until you say go.

= Which AI agents and assistants work with it? =

Any MCP-compatible client over Streamable HTTP - including Claude Code, the Claude desktop and web apps, ChatGPT, Perplexity, Grok, the Gemini app, Meta Muse and Muse Code, Cursor, VS Code with GitHub Copilot, Windsurf, Cline, Zed, Codex CLI, Gemini CLI, OpenCode, n8n, OpenClaw, Hermes Agent, Kimi Code (desktop app and CLI), MiniMax Code and DeepSeek Harness.

= Does it work with DeepSeek, Kimi or MiniMax? =

Yes. Their own coding agents have connection steps on the Connections tab: Kimi Code (desktop app and CLI) installs a small plugin made for your site and signs in through your browser, MiniMax Code (desktop app and CLI) signs in through your browser on https sites and on http://localhost, and DeepSeek Harness connects with an API key kept in its own settings folder, never in the chat. If you use DeepSeek, Kimi, MiniMax, Qwen or GLM models inside Claude Code, Codex, OpenCode, OpenClaw or Hermes Agent, connect through that app's panel instead.

= Does it work with WooCommerce? =

Yes. When WooCommerce is active, 40 store tools light up: products and variations, orders and refunds, coupons, customers, stock, shipping zones, tax rates, payment gateways, and sales reports - so your agent can run the store, not just describe it.

= Does it work with The Events Calendar? =

Yes. When The Events Calendar is active, your agent can create and edit events, venues and organizers, and trash or delete events (venues and organizers are removed with the standard delete-post tool). With Events Calendar Pro it can also manage recurring events - edit a whole series or cancel a single date. Editing one occurrence on its own stays in wp-admin. Changes are undoable, and permanent deletes take a database checkpoint first.

= Can it read Google Analytics and Search Console? =

Yes, through Google's free Site Kit plugin. When Site Kit is active and connected to Google, your agent can read Google Analytics 4 reports (visits, top pages, traffic sources), see Search Console clicks, impressions, click rate and position by page or search query, and run a PageSpeed Insights test of any public page of your site. Analytics and PageSpeed Insights have to be switched on in Site Kit; Search Console always is. Analytics and Search Console reports run up to yesterday. It only reads: nothing changes in Google or in Site Kit. The agent sees what the administrator it works for may see in Site Kit, through their own Google sign-in or a module its owner shares with them. Cowboy MCP has no Google sign-in of its own; without Site Kit these tools do not appear. To keep a connection away from these reports, give it a custom list of tools without them.

= Can it translate my site? =

Yes, with the Polylang plugin (3.7 or later). Your agent finds what is not translated yet, writes the translation and saves it as a draft linked to the original, for posts, pages and other content types you translate with Polylang. It can also translate categories and tags, the site title, tagline and classic widget texts (all of these are live at once), set the language of existing content, and link translations you already have. Polylang itself does not copy event dates or product prices to a translation, so your agent or you add them. Creating a translation leaves the original as it is, and with full access every step can be undone. A drafts-only connection can prepare draft translations of posts and pages for you to publish.

It works with Polylang only, not with WPML or other multilingual plugins. Texts that themes and plugins register in their code are not covered: translate those in wp-admin under Languages > Translations.

= Does it work on a local development site (Local, Studio, MAMP, DevKinsta)? =

Yes. Terminal tools like Codex, Cursor and OpenCode run on the same computer as your local site, so they sign in with OAuth in your browser - no public URL needed. Claude Code and Claude Desktop sign in that way on localhost and https sites; on http:// sites such as Local's `.local` addresses they use an API key instead, and so does Gemini CLI on most local sites. The Connections tab creates the key in one click. An API key works for headless use too. Claude Desktop connects through a small local bridge (`mcp-remote`); the Connections tab detects local sites and shows the ready-to-copy config. Only the cloud-side apps - claude.ai, ChatGPT, Gemini, Grok, Perplexity and Muse - require a public HTTPS address, because they connect from the vendor's servers; a tunnel works for temporary testing, but be aware it exposes your whole dev site while it runs.

= My host or Jetpack already offers MCP. Do I need this? =

Hosting-level MCP servers mostly manage the hosting account - sites, DNS, backups - and WordPress.com's MCP reaches a self-hosted site only through a paid Jetpack plan. Cowboy MCP works inside the site itself, on any host, for free: content, WooCommerce, users, plugins, diagnostics, with undo and an audit log. They can run side by side.

= Should I wait for the official MCP Adapter? =

You don't need to. The Abilities API (WordPress 6.9+) and the official MCP Adapter are a framework: plugins register abilities, and the adapter exposes whatever was registered. Cowboy MCP is a complete, turnkey MCP server with its own toolset, safety layer, undo, audit log, scoping, OAuth connector and Connection Doctor, and it runs on WordPress 6.2 or later without Composer or Node.js. On 6.9+ it registers its tools as abilities, so the adapter can use them too - you can run both side by side.

= How does it compare with Novamira? =

Novamira is built for development and staging copies and gives the agent a PHP shell. Cowboy MCP is built for live sites: typed tools, safe mode, undo, database checkpoints and an audit log, all free, installed from WordPress.org. See the full [Cowboy MCP vs Novamira comparison](https://cowboymcp.com/compare/cowboy-mcp-vs-novamira?utm_source=wporg&utm_medium=listing).

= Can I vibe code my WordPress site? =

Yes - that is what it is built for. Your agent can write and edit theme and plugin code in `wp-content`, run WP-CLI, and read the error log to fix what it broke. Every PHP file is syntax-checked before it lands, and `mu-plugins` (which WordPress recovery mode cannot pause) stays off-limits unless an administrator turns on Power mode - so a cut-off or broken payload cannot take the site down. Take a database checkpoint first (or let auto-checkpoint do it), and every change lands in the undo journal - so vibe coding a live site does not have to be a leap of faith.

= Does it send my data anywhere? =

No telemetry and no phone-home - your data stays on your server. It connects out only to WordPress.org, when your agent installs or updates plugins and themes, to any address you ask your agent to reach, and to the sign-in addresses below. Google reports go through the Site Kit plugin: when your agent asks for one, Site Kit fetches it from Google over the connection you set up there. The plugin needs no account with us: your AI client connects to your site directly, unless you choose to connect it through Cowboy Hub.

**Browser sign-in from AI apps.** When you approve a browser sign-in from an AI app, your site fetches that app's public description file from the app's own site. This happens only while a logged-in administrator has the approval screen open, and the request includes your site's address and the plugin version. The sites it may fetch from are claude.ai, claude.com, anthropic.com, chatgpt.com, openai.com, perplexity.ai, perplexity.com, hermesagent.com, nousresearch.github.io, agent.minimax.io, code.minimax.io, opencode.ai, vscode.dev and insiders.vscode.dev, plus any host an administrator has added. If an administrator turns off **Only allow connections from known AI apps**, it may fetch from any https site the app names.

**Cowboy Hub (hub.cowboymcp.com).** If you start a connection from Cowboy Hub, your site fetches one small public file from hub.cowboymcp.com: the Hub's app description (its name and return address). This happens only while a logged-in administrator has the approval screen open. The request includes your site's address and the plugin version. Nothing else is sent. The Hub is run by Cowboy MCP: [Terms of service](https://hub.cowboymcp.com/terms) and [Privacy policy](https://hub.cowboymcp.com/privacy). To turn Hub connections off, clear **Cowboy Hub connections** under Settings > Cowboy MCP > Settings.

= Does it work with the WordPress Abilities API? =

Yes, both ways, on WordPress 6.9 or newer. Every allowed tool is registered as a `cowboy-mcp/*` ability, so `wp ability run`, the core Abilities REST endpoint, the official MCP Adapter and the AI plugin's Abilities Explorer all reach it - and every call still goes through safe mode, dry run, the audit log and the undo journal. Callers need an administrator account; `wp_cli` and `wp_write_file` are only exposed while Power mode is on. In the other direction, abilities registered by other plugins appear as tools for your agent; they run their own permission checks and are not undoable. Both directions have a switch under Settings. Request formats and examples: [Cowboy MCP 1.6.4 release notes](https://cowboymcp.com/news/cowboy-mcp-1-6-4?utm_source=wporg&utm_medium=listing).

= Does it work on multisite? =

Cowboy MCP is built for single sites and is not network-aware. On a multisite network, activate it on each site you want an agent to manage (not network-wide). Only super admins can open its settings, create keys or approve apps on that site. Checkpoints and user deletes stay inside that site, and the plugin tools recognise network-activated plugins when activating or deactivating.

= Connection problems: 401/404, "registration is closed", a refused redirect host, or a connector that stopped after a staging sync =

Start with the **Connection Doctor** on the Connections tab. It tests HTTPS, the REST API, OAuth discovery and common host blockers (Cloudflare bot rules, ModSecurity-style firewalls, LiteSpeed caching of `/wp-json/`), names the exact problem and gives you a fix. The most common cases:

* **"Registration is closed"** - new AI apps can register only while "New connections" is on. Copying or opening an app from its panel on the Connections tab turns it on for 30 minutes. If an app was already refused, the Connections tab names it with an "Enable for 30 minutes" button: click it, then add the connector again.
* **Connector stopped after a staging sync or database restore** - Reconnect in the AI app and approve again. If the app is refused, click "Enable for 30 minutes" on the Connections tab and reconnect once more. Nothing needs removing.
* **"Not an allowed redirect host"** - the connector only returns approvals to known AI apps and localhost; add another OAuth client's host (for example a self-hosted n8n) under Settings > Connections > Additional allowed hosts.
* **"Missing or invalid Authorization header" although the key is right** - some hosts remove the Authorization header before WordPress sees it. The Doctor detects this and shows the server setting that passes it through. Until then, a connection that uses an API key can send it in an `X-Cowboy-MCP-Key` header instead, for example `--header "X-Cowboy-MCP-Key: mcp_..."`. The same header works on staging sites behind a password prompt (HTTP Basic login). Apps that sign in through the browser always need the Authorization header.
* **Browser sign-in on a subfolder site or a host that blocks `/.well-known/`** - both work for every app except Grok, which looks only at the domain root: Cowboy MCP notices the block and signs apps in under `/wp-json/` instead. If a host blocks that too, the Connections tab says so and shows the server rule to change.
* **Connected, but "no tools"** - the agent sees two gateway tools and discovers the rest on demand; ask it to "discover tools for WooCommerce". If even those are missing, check the key's scope.

Still stuck? Paste the Doctor report into a new topic in the [support forum](https://wordpress.org/support/plugin/cowboy-mcp/) - topics are usually answered within a day.

== Screenshots ==

1. Connections tab - pick your AI tool (claude.ai, ChatGPT, Gemini, Grok, Perplexity, Muse, Claude Code, Codex, Grok Build, VS Code, n8n, OpenClaw, Hermes Agent, and more): one click adds the site to Claude, the other AI apps get the exact link or message to paste, terminal tools get a ready-made command, and every app then signs in through your browser. Connected apps - API keys and app connections - are listed in one table with when each was created and last used, and can be limited to chosen tools or revoked.
2. Settings tab - turn the server on or off, require Safe Mode confirmation for destructive actions, mask personal details in form entries and email logs, turn on Browser sign-in (OAuth) for apps that connect without a key, set a per-key rate limit, tune the undo journal and database checkpoints, and opt in to advanced Power Mode.
3. Activity tab - a per-change undo journal: review every change your agents made and roll any of them back individually, plus one-click database checkpoints you can restore the whole site to.
4. Logs tab - a structured, filterable audit log of every MCP tool call, error, and auth event, auto-pruned after 30 days.
5. About tab - what Cowboy MCP does, with links to the project site and source.
6. One-click browser sign-in - the connector opens a consent screen on your own site that names where you will be sent next and lets you choose full, read-only or drafts-only access; no access is granted until you approve it as an administrator.

== Changelog ==

= 1.7.12 =
* Added support for Google Site Kit. Your agent can read Search Console and Google Analytics reports and run PageSpeed tests. Read only.
* Added support for Polylang. Your agent can find what is not translated yet, create linked draft translations of posts and pages, translate categories and tags, link existing translations, and translate the site title, tagline and classic widget texts, with undo.
* Added support for Oxygen Classic (Oxygen 4). Your agent can change texts, links, images and other settings of pages and templates, add, move or remove elements, and change the site's global colors and fonts, with undo. PHP code stays off limits.
* Added Settings and Support links on the Plugins page.
* Improved: editing Elementor pages now has its own tool. Your agent can change texts, links, images and other settings of single elements, or replace a page's layout, with undo.
* Improved: undo now also brings back attributes, variations and stock in WooCommerce, the orders of a deleted customer, child pages and categories, menu locations, unusual custom field values, HTML in category descriptions, embedded content, what other plugins store on menu items, and the styles of Elementor 4 pages.
* Improved: several edits of the same page or product can be undone together or one after another, also when they were made seconds apart.
* Improved: up-to-date connection steps, and the newest versions of MiniMax Code and Hermes Agent can sign in again.
* Improved: automatic checkpoints no longer push out the ones you made yourself.
* Improved: more natural Indonesian translation. Thanks to ademas-wahyu.
* Fix: refunding a WooCommerce order without an amount now refunds all that is left of it, not 0. An unknown order status, product or coupon is refused.
* Fix: WooCommerce orders your agent creates as processing, on hold or completed now take their stock.
* Fix: changing one Elementor global color or font no longer removes the others or alters the site's custom CSS, and Primary, Secondary, Text and Accent now change in Elementor's own settings.
* Fix: events can be created and edited with a time zone offset written like UTC+5.5.
* Fix: restoring a database checkpoint no longer fails on WooCommerce sites with a long database table prefix, or when a plugin's tables use foreign keys.
* Fix: various fixes to tools and the console.
* Security: hardening. Updating is recommended.

= Earlier versions =

For the changelog of earlier releases, see [changelog.txt](https://plugins.svn.wordpress.org/cowboy-mcp/trunk/changelog.txt).
