# Feinwerk Dashboard Sharing

Share a dashboard with your team. Colleagues subscribe to a read-only copy that updates itself whenever you change the
original.

## Description

**Build a dashboard once and share it with your team: everyone sees your current version, nobody can change it.**

Dashboards in Matomo are personal. If you have built a dashboard that your colleagues should also see, you would
normally have to recreate it for each person. Feinwerk Dashboard Sharing lets you share it instead:

- **Share with specific users or your whole team:** pick the Matomo users who may subscribe, or offer the dashboard to
  all users who can see one of your websites.
- **Always up to date:** a subscriber gets their own copy of the dashboard. When you change your dashboard, the copy is
  updated the next time the subscriber opens it.
- **Read-only for recipients:** subscribers can look at the shared dashboard, but the dashboard offers them no way to
  change the copy's layout. A widget setting they change, such as the number of rows, applies only while the copy is
  open, and the next sync replaces the copy with your version. Your original stays under your control.
- **Stop sharing at any time:** withdrawing a share removes it from the list of available dashboards.
- **Only within your websites:** a shared dashboard is offered only to users who can see at least one of your websites
  (super users see every share). Recipients see the reports with their own permissions, so only for websites they can
  access in Matomo.
- **Light and dark mode; English, German, French, Spanish and Italian.**

The plugin never modifies Matomo core or the bundled Dashboard plugin and keeps shares and subscriptions in tables of
its own, so it survives Matomo updates.

**Works with Feinwerk Dashboard Segment (free):** shared dashboards keep the segment and time range of each widget.

**Get started:** open a dashboard and click *Share dashboard* in the bar at the top, next to the date and segment
selection. Your colleagues find it there under *Import dashboard*.

**More Plugins for Matomo by Feinwerk:** install [Feinwerk Connector](https://plugins.matomo.org/FeinwerkMarketplaceConnector)
from the Matomo Marketplace to discover, install and update all Feinwerk plugins, free and paid, right in your Matomo.
Documentation: [plugins.feinwerk.io](https://plugins.feinwerk.io/en/plugins/FeinwerkDashboardSharing).

## Works with Feinwerk Dashboard Segment

If [Feinwerk Dashboard Segment](https://plugins.feinwerk.io/en/plugins/FeinwerkDashboardSegment) is installed as well,
shared dashboards also carry the per-widget segments and per-widget time ranges you have set. Recipients then see the
same segmented view as you. This is optional: Feinwerk Dashboard Sharing works on its own, and it has no hard dependency
on Feinwerk Dashboard Segment.

## Privacy features

- **No visitor data:** the plugin stores only the shares themselves: the name of a share, the dashboard it comes from,
  the login of its owner, the logins it is offered to and the logins of its subscribers. It reads no tracking data and
  adds nothing to the tracker.
- **Nothing leaves your Matomo:** the plugin sends no data anywhere and loads nothing from outside.
- **Your permissions stay in force:** a share is offered only to users who can see at least one of the owner's
  websites, and every recipient sees the numbers with their own Matomo permissions.
- **Clean removal:** when a Matomo user is deleted, their shares, offers and subscriptions are deleted as well;
  uninstalling the plugin removes its tables.

## Requirements

- Matomo 5
- Matomo 5: version 5.x, Matomo 6: version 6.x
- PHP 8.1 or newer
- The bundled **Dashboard** plugin (active by default).

## Installation

1. Copy this folder to `plugins/FeinwerkDashboardSharing` in your Matomo installation.
2. Activate it: **Administration → Plugins → `FeinwerkDashboardSharing` → Activate**, or on the CLI:
   ```
   ./console plugin:activate FeinwerkDashboardSharing
   ./console core:clear-caches
   ```
   Activation creates the tables the plugin needs.

## Usage

**Share a dashboard**

1. Open the dashboard you want to share.
2. Click **Share dashboard** in the bar at the top, next to the date and segment selection.
3. Enter a name for recipients (up to 100 characters) and choose who may subscribe: **Specific users** (the
   default) with a comma-separated list of logins, or **All users who can see one of your websites**. Admins pick the
   users from a list, which offers a search field when it is long; when the search finds nobody, the text can be added
   as a login with one click, and **Enter logins instead** opens the field for typed logins. A share names at most 500
   users.
4. Click **Share**. The dialog confirms it and tells you where your colleagues find the dashboard.

A dashboard has one share. A shared dashboard reads **Shared** in the bar at the top and is marked in the Dashboard
menu. When you open the dialog again for a dashboard you already share, it shows the current name and recipients (the
selected users first), and **Update share** saves your changes once you have made one. If a change means that some
subscribers no longer receive the dashboard, the dialog asks first and says how many. Their copy stays, but it is no
longer updated. When you rename a share, the copies that still carry its former name take the new one; a name a
subscriber gave their copy stays.

**Import a shared dashboard**

1. Click **Import dashboard** in the bar at the top (on your own dashboards and on synced copies).
2. The dialog says how many dashboards are shared with you (with more than ten, its search finds them by name or
   owner). Choose one and click **Subscribe**. The dashboard is added to your
   dashboards as a read-only copy, marked as synced from its owner. On the copy, widgets cannot be moved, closed or
   minimised, a changed widget setting (for example the number of rows) is not saved, and **Manage Dashboard** offers
   only what does not change the copy's content (for example *Create new dashboard*, *Export dashboard* and
   *Remove dashboard*, which removes the copy).
3. To remove it again, click **Unsubscribe**.

The share dialog first tells you whether the open dashboard is shared, with whom and how many subscribers it has,
and lets you stop sharing it. Your other shared dashboards are listed, folded, under **Your other shares**, where you
can stop sharing them as well.

## API

Everything the dialogs do is also available through Matomo's HTTP API (module `FeinwerkDashboardSharing`), for scripts
and AI assistants. Every call works for the calling user. `idDashboard` is a dashboard number from
`Dashboard.getDashboards`. Ids that are not yours answer with HTTP 404 and name the method that lists the valid ones;
invalid input answers with HTTP 400. Methods that return a list give at most 100 entries unless you add
`filter_limit=-1` (all entries); `filter_limit` and `filter_offset` page through them.

Share a dashboard, or change its share (a dashboard has one share; `shareToAll=1` offers it to everyone who can see one
of your websites, otherwise `targetLogins` lists at most 500 logins separated by commas; a synced copy cannot be
shared, HTTP 400):

    index.php?module=API&method=FeinwerkDashboardSharing.shareDashboard&idDashboard=3&name=Team%20KPIs&targetLogins=anna,ben&format=json&token_auth=...

See what an update would do before you make it (how many subscribers would no longer receive updates):

    index.php?module=API&method=FeinwerkDashboardSharing.getSharePreview&idDashboard=3&targetLogins=anna&format=json&token_auth=...

Read the share of a dashboard, all your shares, or only the numbers of your shared dashboards:

    index.php?module=API&method=FeinwerkDashboardSharing.getShareOfDashboard&idDashboard=3&format=json&token_auth=...
    index.php?module=API&method=FeinwerkDashboardSharing.getMyShares&filter_limit=-1&format=json&token_auth=...
    index.php?module=API&method=FeinwerkDashboardSharing.getMySharedDashboardIds&filter_limit=-1&format=json&token_auth=...

Stop sharing (subscribers keep their copy, which is no longer updated; the answer says how many):

    index.php?module=API&method=FeinwerkDashboardSharing.unshareDashboard&idShare=5&format=json&token_auth=...

List the dashboards shared with you, and subscribe to one (the answer is the number of your new copy):

    index.php?module=API&method=FeinwerkDashboardSharing.getAvailableShares&filter_limit=-1&format=json&token_auth=...
    index.php?module=API&method=FeinwerkDashboardSharing.subscribeToShare&idShare=5&format=json&token_auth=...

Your synced copies, whether a dashboard is one, and updating a copy now (the dashboard does this whenever it is opened;
a dashboard that is not one of your synced copies answers HTTP 404):

    index.php?module=API&method=FeinwerkDashboardSharing.getMyLinkedDashboards&filter_limit=-1&format=json&token_auth=...
    index.php?module=API&method=FeinwerkDashboardSharing.getLinkInfo&idDashboard=7&format=json&token_auth=...
    index.php?module=API&method=FeinwerkDashboardSharing.syncLinkedDashboard&idDashboard=7&format=json&token_auth=...

Unsubscribe (deletes your copy; `dryRun=1` only reports what would happen):

    index.php?module=API&method=FeinwerkDashboardSharing.unsubscribe&idDashboard=7&dryRun=1&format=json&token_auth=...

The logins you can pick as recipients (only for users who may list users, everyone else gets an empty list and types
the logins):

    index.php?module=API&method=FeinwerkDashboardSharing.getShareableUsers&filter_limit=-1&format=json&token_auth=...

## Known limitations

- Subscribers see the owner's changes when they reopen the dashboard, not live while it is open.
- A subscriber cannot change a synced copy through the dashboard; changes made through Matomo's API are replaced by
  the next sync. To change it, the owner edits the original.
- A synced copy is brought up to date and kept read-only in Matomo's dashboard view. Shown on its own through
  Matomo's Widgetize feature, it shows the state of its last sync there and its widgets are not locked.

## License

GPL v3 or later. See the `LICENSE` file.

## Author

Peter Boehlke, [Feinwerk.io](https://feinwerk.io) · support@feinwerk.io
