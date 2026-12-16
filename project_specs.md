# IC Menu Manager — Project Specs

## What it does & who uses it
A WordPress admin plugin that lets a site administrator **remove access** to parts of wp-admin for chosen users, in two places:
1. The **wp-admin left sidebar menu** (Posts, Pages, Plugins, Settings, submenus…)
2. The **top admin bar** (WordPress logo, updates icon, plugin nodes, etc.)

The admin builds reusable **Menu Groups** — a named **block-list** of items to hide **and block**. The admin then assigns a group to **individual users and/or whole roles**. A user's own assignment overrides their role's.

Model: client users are given the full **Administrator** role (so they can do their job), then a group is assigned that *subtracts* the areas they shouldn't touch. Ticked = removed from the menu **and** access-blocked.

**Users:** site administrators. **Affected:** any logged-in user who has a group assigned (including admin-role users).

## Tech stack
- WordPress 7.0 / PHP 8.1 plugin — no framework, no custom DB tables.
- Storage: WordPress **Options API** (catalog + groups + role assignments) and **user meta** (per-user assignment).
- UI: single top-level admin page, native WordPress admin styling + light vanilla JS (no build step).
- Dev/test site: https://malcolmduffin.temp-dns.com (Novamira). Dev loop = build locally → zip → upload → `wp plugin install --force` → activate.
- Releases: GitHub `internetcreation2025/ic-menu-manager`.

## The "catalog" (how we know what items exist)
On every wp-admin load the plugin captures the live `$menu`, `$submenu`, and admin-bar nodes into option `icmm_catalog` (cheap overwrite). The builder UI reads this catalog, so the checklist always reflects the site's real menus (including plugin-added items). Items are identified by:
- Sidebar: WordPress **menu slug** (`plugins.php`, `options-general.php`, `theme-editor.php`, or plugin slugs like `edit.php?post_type=acf-field-group`).
- Admin bar: **node id** (`wp-logo`, `updates`, …).

## Pages & flows (wp-admin, admin-only)
Top-level menu **Menu Manager** (dashicons-menu-alt), three tabs:

**1. Groups**
- List of groups (name, # items blocked, # users/roles assigned).
- Add / Edit → the **builder**:
  - Group name.
  - Panel A — **Admin Sidebar**: every top-level item + nested submenus as checkboxes. **Tick = block/hide.** "Select all/none" per top-level. Ticking a top-level cascades to block its submenus.
  - Panel B — **Admin Bar**: flat checkbox list of admin-bar nodes. Tick = block/hide.
  - Save / Delete.

**2. Assignments**
- **Roles** table: each role → group dropdown ("— None —" default). Warning shown when assigning a group to *Administrator*.
- **Users** table: search a user → group dropdown. Per-user assignment overrides role.

**3. Menu Order** (added v1.2.0)
- A drag-and-drop (plus ↑/↓ buttons) list of the **top-level** sidebar items from the live catalog.
- Sets **one global order** applied site-wide to everyone. Save Order / Reset to default.
- Composes with groups: items a group hides simply don't appear; newly-installed plugins are appended at the end until moved. Submenu order is left to WordPress (out of scope for v1.2.0).

## Data models
- `option: icmm_catalog` → live `{ menu:[…], submenu:{…}, adminbar:[…] }` snapshot for the builder.
- `option: icmm_groups` → `{ group_id: { name, block_menu:[slug…], block_submenu:{parent:[slug…]}, block_adminbar:[node_id…] } }`
- `option: icmm_role_groups` → `{ role_key: group_id }`
- `user meta: icmm_group` → `group_id` (per-user override)
- `option: icmm_menu_order` → `[ slug, … ]` global top-level sidebar order (v1.2.0)

## Runtime behaviour — hide **and** block
- `admin_menu` (pri 999): for the current user's effective group, `remove_menu_page()` / `remove_submenu_page()` every blocked item. Blocking a top-level also removes its submenus.
- `admin_init` (pri 1) **access guard**: compute the requested admin page (core `$pagenow`, else `?page=` slug). If it's blocked → redirect to Dashboard (or profile.php if Dashboard is also blocked) with a "no access" notice. This is what makes blocking real — a pasted URL is stopped, not just hidden.
- `admin_bar_menu` (pri 999): `remove_node()` for every blocked admin-bar node.
- **Effective group:** per-user assignment > first matching role assignment > none.
- **Menu order (v1.2.0):** `custom_menu_order` returns true only when a saved order exists; `menu_order` reorders top-level slugs — saved order first (those still present), then separators / new items in their original order. Applies to everyone; whitelisted against the live catalog on save so only real slugs persist.

## Seeded group — "IC Client" (created on activation)
A ready-made group blocking (each "if present" item resolved against the live catalog by title, skipped if absent):

**Sidebar:** Plugins (`plugins.php`), Settings (`options-general.php` + submenus), Appearance → Theme File Editor (`theme-editor.php`), Novamira*, HustleWP Pro*, ACF*.
**Admin bar:** WordPress logo + its dropdown (`wp-logo`), Updates icon (`updates`), Novamira*.

*Resolved by title match against the catalog; if the plugin isn't installed the item is simply omitted. Because resolution needs the live catalog, the seed is applied/repaired on the first admin load after activation.

## Safety (so nobody gets locked out permanently)
- **No group assigned = fully unrestricted.** The master admin simply never assigns themselves a group.
- **Kill-switch:** `define('ICMM_SAFE_MODE', true);` in `wp-config.php` disables all restrictions for everyone — documented escape hatch.
- The **Menu Manager page** is only shown/reachable to users **without** an active group (i.e. unrestricted admins); a restricted client can't reach the plugin's own settings.
- Assigning a group to the **Administrator role** shows a clear warning (it would restrict *every* admin, including you).
- Uninstall leaves data in place (no automatic destructive cleanup in v1).

## "Done" looks like
- Installs/activates cleanly on the dev site (no PHP 8.1 errors).
- "IC Client" group exists on activation with the correct items blocked (resolved from the live catalog).
- Admin can create/edit groups and assign them to a role and a user.
- Logged in as a test user with IC Client: Plugins/Settings/Theme File Editor/Novamira/HustleWP/ACF are gone from the sidebar **and** return "no access" if their URLs are pasted; the WP logo, updates icon and Novamira node are gone from the admin bar. The master admin is unaffected.
- Verified by loading wp-admin as that test user (temporary admin-access link) and confirming both the menus and the URL blocks.

## Client Dashboard + quiet admin (v1.3.0, APPROVED 22 Oct 2026)

### What it does & who uses it
Gives restricted clients a clean, useful wp-admin. Both parts are switched on **per group** (so a client group gets them; IC's own unrestricted logins never do):
1. **Hide admin notices:** the banners that plugins and WordPress add (update nags, "rate us", licence reminders, upsells) are hidden for users in that group, on every wp-admin screen.
2. **Shortcut dashboard:** the default Dashboard (widgets, Welcome panel) is replaced with a greeting header and a grid of tiles, one per **main sidebar section** the admin has ticked for that group.

### Pages & flows
**Group builder, new panel C "Dashboard"** under the Sidebar and Admin Bar panels:
- Tickbox: **Hide admin notices** for this group.
- Tickbox: **Use the shortcut dashboard** for this group.
- **Dashboard tiles:** every top-level sidebar section from the catalog (except Dashboard itself) with a tickbox. Ticked = shown as a tile. A section ticked as *blocked* in panel A has its tile tickbox disabled, since the client can't reach it.

**What the client sees on Dashboard:** greeting ("Good morning, Angela") with the site name and a "View website" button, then the tiles. Each tile uses the section's own sidebar icon and name and links to the same place the sidebar does. Tiles appear in the site's Menu Order. Native WordPress admin look, cards with subtle hover lift, responsive to phone width. No emoji, no gradients.

### Data model
Three new keys on each group in `icmm_groups` (existing keys untouched):
```
hide_notices:    bool
dashboard:       bool
dashboard_tiles: [ top-level menu slug, ... ]
```
`ICMM_Groups::normalise()` carries them (default off / empty), so v1.2.0 groups behave exactly as before.

### Runtime behaviour
New class `includes/class-icmm-dashboard.php`, acting only when the current user's effective group has the feature on (respects `ICMM_SAFE_MODE` and "no group = unrestricted").
- **Notices:** at `in_admin_header` (runs just before notices print) remove every callback on `admin_notices`, `all_admin_notices`, `user_admin_notices`, `network_admin_notices`, then re-add ICMM's own "no access" notice. On the Dashboard a CSS rule also hides notices injected later by JavaScript.
- **Kept:** feedback WordPress prints inside the page itself ("Post updated", "Moved to Trash", "Settings saved" on Settings screens). A plugin page that reports its own save result through the notices hook will lose that message; accepted trade-off.
- **Dashboard:** on `load-index.php` (plain Dashboard only, not `index.php?page=`), render the tile page between the standard admin header and footer and stop, so no widget code runs. Tiles are built from the live `$menu`/`$submenu` (already pruned by the group and sorted by Menu Order), so a tile can never point at a blocked page.

### Redirect-loop fix (v1.3.0)
Port of the betterconnected live patch (30 Jul 2026): in `guard_access()`, never redirect a user onto the landing page itself (plain `index.php` or `profile.php`, no `?page=`). Fixes ERR_TOO_MANY_REDIRECTS when a group blocks both Dashboard and Profile, and stops the updater reverting the live hotfix.

### Third-party services
None.

### Rollout
1. Build + test on the dev site (malcolmduffin.temp-dns.com) with a test client user.
2. Mike approves, then release v1.3.0 on GitHub (fleet delivery via ICJD).
3. InvestFife: ICMM not installed (checked 22 Oct 2026). Install on **staging** first, build an "InvestFife Client" group, review with Mike; live only when Mike asks.

### "Done" looks like
- As a test client in a group with both tickboxes on: Dashboard shows only greeting + ticked tiles in Menu Order; no notice banners on Dashboard, Posts, Pages or a plugin page; saving a post still shows "Post updated".
- A tile for a section the group blocks never renders.
- IC's unrestricted admin sees the normal Dashboard and all notices.
- Saving a group keeps its dashboard settings; a v1.2.0 group with no new keys behaves exactly as before.
- Group blocking Dashboard + Profile no longer loops.
- No PHP warnings, no console errors; checked desktop and phone width.

## Admin Branding (v1.4.0, APPROVED 15 Dec 2026)

### What it does & who uses it
Lets IC give each client site its own branded admin area: the client's logo and colours, a branded login page, and a richer welcome dashboard. It's based on the Yeates Physio mock-up (claude.ai/artifact/GxgiqffWtHmPf7GFA5o6Pk).

**Off by default, per site.** The settings live in that site's own database, so every client is different. When a site updates to v1.4.0, nothing changes until IC opens the Branding tab on that site and switches it on.

### Pages & flows
**New tab "Branding"** in Menu Manager, which only unrestricted admins can reach, like the other tabs.
- **Master switch:** "Brand this site's admin area". It's off by default. When it's off, every setting below is kept but none of it is applied.
- **Identity:**
  - Logo for light backgrounds (used on the login page)
  - Logo for dark backgrounds (used in the sidebar)
  - Both are chosen from the Media Library.
- **Colours:**
  - **Main colour:** sidebar and headings, e.g. Yeates navy #14285a.
  - **Accent colour:** buttons, links, the active menu item, e.g. #2a6aa5.
  - Live preview swatch.
  - The plugin works out hover and tint shades itself, and checks that the white text stays readable.
- **Login page:**
  - Photo, chosen from the Media Library.
  - Small label, e.g. "WEBSITE EDITOR".
  - Headline, e.g. "Keep your website up to date, in a few clicks."
  - On/off for the "Back to the website" link.
- **Support card:**
  - Heading, e.g. "Need a hand?"
  - Phone, email, and one line of text.
  - It shows on the dashboard and in the admin footer.
- **Live-site card:**
  - Photo, which can be the same as the login photo.
  - Website address. Defaults to the site address; can be set separately for headless sites, e.g. philipyeates.co.uk rather than admin.philipyeates.co.uk.
- **Who sees the branded admin:**
  - The login page is branded for everyone, because nobody is signed in yet.
  - Inside wp-admin, it's per group: new tickbox "Use the branded look" in group panel C. IC's own unrestricted logins keep the standard WordPress look, so it's always obvious which view you're in.

**Group builder, panel C additions** (per group, so different user types can get different tiles):
- "Use the branded look" tickbox.
- Each ticked dashboard tile gets two optional text boxes:
  - **Label:** e.g. "Our team" instead of the menu name "Team".
  - **Short description:** e.g. "Profiles, photos and qualifications".

### What the client sees
- **Login page:**
  - Split screen. The photo on the left with a dark tint in the main colour, the light logo, the label and the headline. The sign-in form sits on a white panel on the right.
  - It stays the standard WordPress login underneath, with only the styling and text changed. That keeps password reset, 2FA plugins and security plugins working.
- **Sidebar and top bar:**
  - The sidebar is in the main colour, with the dark-background logo at the top.
  - The active item and hovers use the accent colour.
  - The top admin bar is restyled to match and shows "View the website".
- **Dashboard:** the existing shortcut dashboard, upgraded to the mock-up layout.
  - **Header:** greeting and the heading "What would you like to update today?"
  - **Tiles:** each tile shows its icon, label, description and an automatic count, e.g. "3 published", for sections that are a post type shown on the website. Private types, such as contact-form enquiries, get no count (v1.4.1).
  - **Right-hand column:**
    - **"Your website is live" card:** photo plus a "View the website" button.
    - **"Recently updated":** the last 5 things this user is allowed to edit, with links.
    - **Support card.**
- **Footer:** "Website by Internet Creation" plus the support phone and email, replacing "Thank you for creating with WordPress".
- **Fonts:** the WordPress system font stays. No Google Fonts are loaded in the admin, so nothing is sent to Google.

### Data model
- **New option `icmm_branding`.** It only exists once the tab is saved; no option means branding is off.
  ```
  enabled: bool
  logo_light_id: int
  logo_dark_id: int
  colour_main: hex
  colour_accent: hex
  login_photo_id: int
  login_label: string
  login_headline: string
  login_back_link: bool
  site_photo_id: int
  site_url: url
  support_heading: string
  support_phone: string
  support_email: email
  support_text: string
  ```
- **New keys on each group** in `icmm_groups`, carried by `normalise()` and off or empty by default:
  ```
  branded: bool
  tile_text: { menu slug: { label, desc } }
  ```

### Runtime behaviour
New class `includes/class-icmm-branding.php`. It does nothing unless `icmm_branding.enabled` is true, and nothing at all under `ICMM_SAFE_MODE`.

| Area | Hooks | What it does |
|---|---|---|
| Login | `login_body_class`, `login_enqueue_scripts`, `login_header`, `login_footer`, `login_headerurl`, `login_headertext`, `login_site_html_link` | Adds one stylesheet with inline colour variables, the photo panel (`login_header`), the support line (`login_footer`), the logo link and the "Back to" link. The re-login pop-up inside wp-admin keeps the plain look. |
| Admin look | `admin_body_class`, `admin_enqueue_scripts`, `admin_bar_menu` | Only when the user's group has `branded` ticked. Adds one stylesheet that sets CSS variables from the colours (sidebar logo is a CSS background), and the "View the website" top-bar link. WordPress 7.x block editor brand colours are overridden too, so editor buttons use the accent. |
| Footer | `admin_footer_text`, `update_footer` | Only when the user's group has `branded` ticked. |

**Dashboard:** `ICMM_Dashboard::render()` uses the new layout when the group has `branded` ticked, and the v1.3.0 layout otherwise.

**Counts and "Recently updated":** these use normal WordPress queries limited to what the user can edit, and are cached for one request.

**Saving the Branding tab:**
- Admin-only, nonce-checked.
- Colours are checked to be valid hex.
- Media IDs are checked to be images.
- All text is sanitised.

### Third-party services
None.

### Rollout
1. Build and test on the dev site (malcolmduffin.temp-dns.com). Confirm that a site where branding has never been switched on looks exactly as it did on v1.3.0.
2. Mike approves, then release v1.4.0 on GitHub. Fleet sites update but look unchanged.
3. Yeates Physio (admin.philipyeates.co.uk):
   - Fill in the Branding tab with the Yeates logo, colours, front door photo and IC support details.
   - Tick "Use the branded look" plus tile text on the ic-client group.
   - Mike reviews it before the client is told.

### "Done" looks like
- After updating, a site with branding never switched on looks identical to v1.3.0: login, sidebar, dashboard and footer.
- With branding on:
  - The login page shows the photo, logo and headline, and sign-in, "Lost your password" and a wrong-password error all still work and look right.
  - A test client in a branded group sees the coloured sidebar with the logo, the new dashboard with tile labels, descriptions and counts, Recently updated, the support card and the branded footer.
  - IC's unrestricted admin still sees standard WordPress.
- Turning the master switch off puts everything back instantly, with the settings kept.
- `ICMM_SAFE_MODE` turns it all off.
- No PHP warnings and no console errors. Checked at desktop and phone widths.

## Site icon on the Branding tab (v1.5.0, APPROVED 15 Dec 2026)

### What it does & who uses it
Lets IC set a site's browser-tab icon (favicon) from the Branding tab, next to the logos, instead of going to Appearance → Customise → Site Identity. The icon shows in browser tabs, bookmarks and phone home-screen shortcuts for the login page and the admin. On a normal (non-headless) WordPress site, it also shows on the public website, the same as setting it in the Customiser.

### Where it's stored
- **WordPress's own Site Icon setting (`site_icon`), not a new copy.** The Branding tab is just a second door to the same setting, so the two can never disagree. A site that already has an icon shows it in the field straight away. Yeates already has one: attachment 136.
- **It works whether or not the branding master switch is on.** The icon is a WordPress setting, not part of the branded look. Nothing changes on any site until someone picks an icon and saves.

### Pages & flows
- **New "Site icon" field** in the Identity section, after the two logos, using the same Media Library picker.
- **Hint under the field:** "Square image, at least 512 × 512 pixels. Also used on the public website for normal WordPress sites."
- **Saving:**
  - Only updates `site_icon` if the choice changed, so saving other branding settings never touches it.
  - The image must be square and at least 512 × 512. Otherwise the old icon is kept and a red notice explains why.
  - It creates the small sizes browsers ask for (32, 180, 192 and 270 px), the way the Customiser does, so tabs look sharp.
  - "Remove" clears the site icon, and WordPress goes back to its default.
- **Preview card:** a small browser-tab strip showing the icon next to the site name.

### Data model
No new storage. The `site_icon` option is WordPress core. `icmm_branding` is unchanged.

### "Done" looks like
- The Yeates Branding tab shows its current icon. Saving other branding fields leaves the icon alone.
- **On the dev site:**
  - Picking a square image and saving changes the icon in the browser tab on the admin and the login page.
  - A non-square or too-small image is refused with a clear message, and the old icon stays.
  - Remove works.
- The icon also appears under Appearance → Customise → Site Identity, which proves it's the same setting.
- No PHP warnings and no console errors. Release v1.5.0 on GitHub, then update Yeates.

## Out of scope for v1
- Front-end (public site) navigation menus — wp-admin only.
- Multisite network admin.
- Import/export of groups.

## Fix: "Add new" blocked for every content type (v1.5.1, APPROVED 16 Dec 2026)
- **Bug:** a group that blocks Posts (`edit.php`) also blocks its "Add New" submenu, `post-new.php`. The access guard matched `post-new.php` for every post type, so restricted users were redirected away from "Add new" on pages, team members, reviews and other custom types (found on Yeates).
- **Fix:** the guard treats `post-new.php` like `edit.php`: blocked only for plain posts (no `post_type`, or `post_type=post`).
- **Done looks like:** on Yeates, the IC Client user can open "Add new" for pages, team members, treatments, conditions and reviews; `post-new.php` (Posts) is still blocked. Release v1.5.1 on GitHub, then update Yeates.

## Google Analytics card on the branded dashboard (v1.6.0, APPROVED 16 Dec 2026)

### What it does & who uses it
- A **Website visitors** card on the branded dashboard, under "Your website is live", for the client.
- It shows the last 28 days (to yesterday) against the 28 days before:
  - Visitors (GA4 active users) and Page views, each with the % change
  - the 5 most-viewed pages
- Underneath: "Counts visitors who accepted cookies" and an "Open Google Analytics" link.
- Replaces Site Kit, which we no longer use.

### Pages & flows
- New **Analytics** tab in Menu Manager (admins with no group only, like the other tabs). It has:
  - **GA4 property ID** (numbers only)
  - **Service account key**: paste the JSON file's text. Once saved it is never shown again; the tab shows "Key saved for <service account email>" and a "Remove key" tickbox.
- Saving clears the cache and tests the connection straight away. The notice then shows either "Connected: N visitors in the last 28 days" or Google's reason for refusing.

### Data model
- Option `icmm_analytics` (not autoloaded): `property_id`, `key` (the JSON text).
- Transient `icmm_ga_summary`: the figures, kept for 6 hours. A failure is kept for 15 minutes, so a broken key doesn't call Google on every dashboard load.

### Runtime behaviour
- Sign in to Google as the service account:
  - a JWT signed with `openssl_sign` (RS256), sent to oauth2.googleapis.com/token
  - scope `analytics.readonly`
- One `batchRunReports` call to the Analytics Data API v1beta does two reports:
  1. totals for both date ranges
  2. top pages by page views (pagePath + pageTitle, merged by path)
- Page titles have the " | Site name" ending removed, and "/" shows as "Home page".
- Not configured: no card. Failure: "Visitor numbers aren't available right now." Admins (no group) also see Google's reason.
- Only `wp_remote_post`, with an 8-second timeout. No libraries.

### "Done" looks like
- Figures match GA's own report for the same dates.
- Wrong or missing key: friendly message, no PHP errors.
- Clients never see the key or the tab.
- `php -l` is clean; the card looks right on desktop and narrow screens.
