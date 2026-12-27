# Changelog

## 5.9.0

- After sharing, the dialog shows the result alone, with "Copy link for recipients" as its main button. "Change recipients"
  brings the form back.
- The link for recipients says who shares the dashboard and what the copy is, in one line each.
- "Your other shares" no longer cuts off the recipients on a wide screen.
- Matomo for WordPress: sharing, subscribing and all other changes work there. Until now they failed with an error message.
- After "Stop sharing" the dialog says "Close" instead of "Cancel", and names the subscribers only if there were any.
- The page that installs the Feinwerk Connector is translated into all 29 languages, except for two rarely shown messages.
- A double click on "Stop sharing" or "Unsubscribe" no longer answers the question that follows.
- Installing the Feinwerk Connector: Matomo remembers an installation that was interrupted, for example by a time limit or a
  full disk. The page then offers the installation again and never activates an incomplete connector.
- Installing the Feinwerk Connector: it also works on servers whose database ends idle connections early.
- Installing the Feinwerk Connector: the page says when another installation is still running, and when the connector's
  folder is a link or a git checkout, how to update the connector there.
- "Cancel" right after a click on "Share" or "Update share", while the recipients are still being checked, now cancels:
  nothing is saved.
- After "Stop sharing" the dialog also names a subscriber who has subscribed since the dialog was opened.
- Long logins, for example e-mail addresses, stay inside the list of users, also on a phone.
- API: `getShareForMe` also names the owner of a share you can subscribe to.

## 5.8.0

- 24 more languages: Basque, Brazilian Portuguese, Bulgarian, Catalan, Chinese (simplified and traditional), Czech, Danish,
  Dutch, Finnish, Greek, Hungarian, Indonesian, Japanese, Korean, Norwegian (Bokmål and Nynorsk), Polish, Portuguese,
  Romanian, Swedish, Turkish, Ukrainian and Vietnamese. A text that is not translated yet appears in English.
- The link for recipients shows the dashboard it was sent for, not the whole list. "Show all shared dashboards" lists the
  others.
- Right after sharing, "Copy link for recipients" is a button in the confirmation.
- After opening a link to a dashboard you share yourself, or one that is not meant for you, the focus is on "Close", no
  longer on the "Subscribe" button of another dashboard.
- The import dialog without shared dashboards always says correctly whether you have subscribed to any yet.
- The share dialog suggests the dashboard's right name also before the dashboard has finished loading and after a renaming.
- "All users of the website ..." in the share dialog now reads "All users with access to the website ...": it means Matomo
  users, not the visitors of the website.
- Installing the Feinwerk Connector: if the installation fails, for example because of a firewall, the page says so and shows
  "Try again" and the steps to install the connector by hand. The focus is on the message, so that screen readers start
  there.
- Installing the Feinwerk Connector: if copying the files fails, for example because the disk is full, the incomplete
  connector is removed again.
- Installing the Feinwerk Connector: if the download brings no file, the installation stops with a message.
- Installing the Feinwerk Connector: a second click, for example after reloading the page, waits until the first
  installation has finished, for up to 20 seconds.
- Installing the Feinwerk Connector: the command for the command line has a copy button and wraps on a phone.
- Logins typed with a Chinese or Japanese comma between them are recognised as separate logins.
- Spanish: the button that saves a changed share has a shorter text, so the buttons of the dialog stay in one row.
- Changed: the plugin needs Matomo 5.12 or newer. On an older Matomo 5 version 5.7.0 keeps working; update Matomo to get
  new versions.

## 5.7.0

- Share a dashboard with all users of one website: "All users of the website ..." in the share dialog, for the website you
  have open. Users who get access to the website later can import the dashboard as well; whoever loses the access gets no
  more updates. API: `usersOfSite` in `shareDashboard` and `getSharePreview`, `idsite` and `site_name` in
  `getShareOfDashboard` and `getMyShares`.
- Administration, System, "Shared dashboards" (super users): lists what all users share, and hands a share over to another
  user, for example before you delete its owner's account. The new owner gets the dashboard with its widget settings,
  recipients who have a website in common with the new owner keep receiving it. API: `getAllShares`,
  `getHandOverPreview`, `handOverShare`.
- "Copy link for recipients" on a shared dashboard: whoever opens the link signs in to Matomo and finds the dashboard ready
  to import. Nobody else learns anything from the link. API: `getShareForMe`.
- "Keep as my own dashboard" next to "Unsubscribe": a synced copy stays as your own dashboard that you can edit. It then
  no longer follows the owner's changes. API: `keepCopy`.
- "Import dashboard" shows how many dashboards shared with you are waiting, for example "Import dashboard (1)". If nobody
  has shared a dashboard with you yet, the import dialog says so.
- The share dialog names the users you have selected. Enter in the user search also selects the login you typed in full
  when other logins contain it.
- On a phone a long user list starts with its first 20 users and "Show all users".
- A synced copy that is no longer updated, because its owner and you have no website in common any more, now says so.
- When you rename a share, subscribers who no longer have a website in common with you no longer see the new name.
- When the last recipient of a share is deleted as a user, the share ends as well and its dashboard no longer reads
  "Shared".
- The import dialog says how many dashboards you can still subscribe to.
- When the list of users in the share dialog cannot be loaded, the dialog says so and offers "Try again".
- A shared dashboard whose copy you had removed while the plugin was deactivated is offered to you again.
- The buttons in the bar at the top fit from the start, without a second row showing for a moment.
- API: `getLinkInfo` also says whether a copy still follows the owner's changes (`active`) and, if not, why (`reason`).

## 5.6.0

- When the bar at the top is short of space, "Import dashboard" and then "Share dashboard" first show a short label and
  only then their icon alone.
- On a phone the share dialog scrolls as one: the user list no longer scrolls inside it.
- Users who may not list users see only the field for logins in the share dialog, with a short hint below it.
- In the user search, Enter selects the one user found. On a phone the number of selected users stands right below the
  search.
- The question before you stop sharing looks the same in the status line and in the list of your other shares.

## 5.5.0

- A synced copy is brought up to date every time you open it, also when you switch to it from the menu, and its widgets
  load only once when the owner has not changed it. With Feinwerk Dashboard Segment active, this follows with Dashboard
  Segment's next release.
- The share dialog starts new shares with "Specific users", offers a search field for long user lists, shows the
  selected users of a share first and activates "Update share" once you have changed something. A list that cannot be
  loaded offers "Try again". When the search finds nobody, you can add the text as a login with one click; the field
  for typed logins opens with "Enter logins instead". A line below the list says how many users are selected.
- The share dialog of a shared dashboard opens on what is shared and with whom, so on a phone no keyboard covers it.
- A shared dashboard reads "Shared" in the bar at the top and is marked in the Dashboard menu.
- When the bar at the top is short of space, "Import dashboard" shows only its icon before "Share dashboard" does.
- The status line of the share dialog names up to five recipients and how many more; the import dialog says how many
  dashboards are shared with you and offers a search by name or owner when more than ten are; on a phone your other
  shares take two lines.
- The installation page of the Feinwerk Connector finds an installed connector more reliably.
- Renaming a share renames the copies that still carry its former name; a name a subscriber gave their copy stays.
- A share names at most 500 users.
- API: syncLinkedDashboard answers HTTP 404 for a dashboard that is not one of your synced copies, a synced copy cannot
  be shared (HTTP 400), and getMySharedDashboardIds lists the numbers of your shared dashboards.
- A synced copy removed while the plugin was not active (for example during an update of Matomo) no longer leaves its
  subscription behind: it is dropped once the plugin runs again, so it does not take over the next dashboard you create
  or that is copied to you.
- Your main dashboard can be shared before you have changed it.
- Pages without the dashboard menu (Administration, embedded dashboards) no longer ask for your synced copies.
- Screen readers read out the confirmations of the share dialog; the audience choice and the user list are named groups.

## 5.4.1

- Cancel, Close, Stop sharing and the other secondary actions in the dialogs are outlined buttons and no longer look like
  plain text.
- After a lost connection the dialogs and the notice on a copy show an error message and their buttons work again.
- The import list shows who shares each dashboard on a line of its own, so long names stay readable on a phone.
- The questions before something ends (Stop sharing, Unsubscribe, an update that drops subscribers) are shown as a
  warning, one at a time, and screen readers read them out. Escape takes each of them back.
- The messages of the share dialog stay in view when the dialog is scrolled, for example on a phone, and its buttons no
  longer cover the list of your other shares.
- Stopping several shares quickly one after the other no longer makes the buttons of the dialog disappear.
- Long logins stay inside the share dialog.
- Buttons inside notices keep the dialog background and stay easy to read.
- On a phone the buttons of the dialogs and questions use the full width.
- After a failed action the keyboard focus returns to the button that started it.
- The dialog title sits evenly in its header next to the close button.
- Escape no longer takes the question back while Stop sharing is already running.
- The main buttons of the dialogs (Share, Update share, Subscribe) and of the Feinwerk Connector installation page use
  Matomo's brand colour with stronger contrast, so their labels are easy to read in light and dark mode.
- In French, punctuation and quotation marks stay with their words on narrow screens.
- A synced copy shows every widget once. On Matomo 5.0.0 to 5.7.0 widgets appeared two or three times when the copy was
  opened from the menu, and on slow servers this could also happen with later versions.
- If activating the Feinwerk Connector fails after its download, its page offers Activate instead of Install.
- Changing the date while a copy is being brought up to date no longer leaves it on the old state until the page is
  reloaded; with older Matomo 5 versions it catches up the next time you open the copy.
- If the connection is lost right after sharing, the dialog still confirms that the dashboard is shared.
- With Feinwerk Dashboard Segment installed, the buttons in the top bar keep their labels wherever there is room.

## 5.4.0

- A dashboard has one share: sharing it again updates that share instead of adding a second one. The share dialog
  opens with the current name and recipients, asks before subscribers would stop receiving updates, and confirms when
  it has saved (for a new share it says where your colleagues find it).
- On a synced copy, widgets can no longer be moved, closed or minimised, a changed widget setting such as the number
  of rows applies only while the copy is open, and Manage Dashboard offers only what does not change the copy's content,
  such as Create new dashboard, Export dashboard and Remove dashboard.
- The page that installs the Feinwerk Connector (Administration, super users only) shows its progress, takes no second
  click, offers a fresh button when Matomo's security check has expired, and follows your language.
- API for scripts and AI assistants: every method describes its parameters and answers. Stop sharing and Unsubscribe
  answer 404 for an id that is not one of yours and report what changed, Unsubscribe can be tried first with
  `dryRun=1`, and the new methods `getShareOfDashboard` and `getSharePreview` show a share and what an update would do.
  Listing your shares no longer deletes anything; shares of removed dashboards are cleaned up once a day.
- The share and import dialogs and the notice on a synced copy use Matomo's own buttons, checkboxes and info notice,
  in light and dark mode. The share dialog first says whether the open dashboard is shared and with whom, then shows
  the form; your other shares are folded below it. The import dialog explains what subscribing does, and after
  subscribing the new copy opens and its notice confirms it. Import dashboard stays in the top bar on a synced copy, and
  the buttons there also open with the space bar.
- API error messages name the parameter, its value and the method that lists the valid values; `getMyShares` and
  `getAvailableShares` also say when a share was created. The documentation of the list methods says how to get more
  than Matomo's default of 100 entries (`filter_limit=-1`).
- The share and import dialogs load faster with many shares: they read the details of all shares at once.
- The share and import dialogs now work with the keyboard and screen readers: the focus moves into them, Escape closes
  them and the focus returns to the button that opened them.
- Stop sharing and Unsubscribe ask once before they act and say what happens: after Stop sharing, subscribers keep their
  copy, but it no longer updates.
- A missing recipient or a failed action now shows a message inside the dialog or notice that names the cause, instead
  of Matomo's general error box.
- The lists in the dialogs show a loading note, the link in the notice of a synced copy and its menu icon are easier to
  read, and the suggested share name follows your language.
- When Matomo's bar at the top would otherwise need a second row, the buttons Share dashboard and Import dashboard show
  only their icons; the label appears in the tooltip.

## 5.3.0

- The plugin now speaks French, Spanish and Italian as well as English and German.
- While the free Feinwerk Connector is not active, super users find Administration › Feinwerk Plugins › Install
  Feinwerk Connector: one click installs and activates it, after Matomo's password check. With `connector_installer = 0`
  in the section `[FeinwerkMarketplaceConnector]` of `config/config.ini.php` the entry stays hidden for all Feinwerk
  plugins.

## 5.2.0

- The buttons Share dashboard and Import dashboard now sit in Matomo's bar at the top, next to the website, date and
  segment selection, instead of a line of their own above the widgets. They look like the other buttons there and
  appear only while one of your own dashboards is open.

## 5.1.0

- The plugin's API now answers errors with a fitting HTTP status instead of 200: 400 for invalid input, 404 for a
  dashboard or share that does not exist or is not offered to you. Scripts that call the API can rely on the status.
- The database now tells logins apart that differ only in case: the update changes the login columns of the plugin's
  three tables so that "Anna" and "anna" are two users there too. It changes no data; a share for a login typed in
  another case ("Bob" for bob) still reaches that user.
- The demo link in the Matomo Marketplace works again.

## 5.0.2

- Security: shares and subscriptions are now kept strictly apart for users whose logins the database treats as the same
  (possible on some installations, for example with "ß" and "ss"). One such user could see shares meant for the other
  or change the other user's shares and subscriptions. Please update.
- My shares now shows the number of subscribers as "Subscribers: 4".
- Shorter plugin description.

## 5.0.1

- The feedback question in the share dialog and the tips from Feinwerk (in the share dialog, on the start page of the
  administration and at the end of the Campaigns, Ecommerce overview and Goals overview reports) are removed again. The
  plugin shows no notes on other Feinwerk offers.

## 5.0.0

- At the end of the share dialog you can now tell us whether dashboard sharing is helpful for you, and open the
  Feinwerk support form. Your Matomo server sends only your answer with the plugin and Matomo version, the browser
  family and the language of Matomo, nothing about you, your websites or your visitors. `feedback = 0` in the section
  `[FeinwerkDashboardSharing]` of `config/config.ini.php` switches the question off.
- Tips from Feinwerk: admins and super users see short notes on other Feinwerk offers, one line at the end of the share
  dialog, one banner on the start page of Matomo's administration and one box at the end of the Campaigns, Ecommerce
  overview and Goals overview reports. Nothing is loaded from outside, "×" hides a tip for 30 days, and
  `promotions = 0` in `[FeinwerkDashboardSharing]` (or in `[FeinwerkMarketplaceConnector]` for all Feinwerk plugins)
  switches them off. Shared dashboards never show them.
- Version numbers now follow Matomo: 5.x for Matomo 5 (this release follows 1.0.4), 6.x for Matomo 6.

## 1.0.4

- Shared dashboards are now offered only to users who can see at least one of the owner's websites, also when they
  were shared with a list of logins. Super users see every share. Before, a share with all users reached every user of
  the Matomo instance, and with it the owner's login. A copy whose owner no longer has a website in common with you is
  no longer updated; you keep its last version.
- The option for sharing with everyone now says who that is: all users who can see one of your websites.
- A subscribed copy no longer takes over widget settings that would change the website, period or segment of a widget,
  or the account it is loaded with. Matomo already refused data of websites the subscriber cannot access; now such
  settings are not copied at all. The metrics picked for a graph and, with Feinwerk Dashboard Segment, the segments and
  time ranges of single widgets are still carried over.
- Share names are limited to 100 characters, the length Matomo allows for dashboard names. Before, subscribing to a
  share with a longer name could fail.
- A share name entered through the HTTP API is stored exactly as entered, like a name entered in the share dialog.
- When the plugin is activated, it removes the shares and subscriptions of users who were deleted while it was
  inactive, so a new user with the same login does not get them.

## 1.0.3

- Subscribing to a shared dashboard no longer replaces your own main dashboard if you had never changed it. The shared
  dashboard is added next to it.
- After "Unsubscribe" your main dashboard opens right away, without an error message in the background.
- If the list of shares or users cannot be loaded, the share dialog and the import list now say so instead of staying
  empty.
- Spaces before or after the share name and the user logins are no longer stored.
- The "Share" button keeps its colour when you point at it.
- If an earlier version had put a shared dashboard in the place of your main dashboard, "Unsubscribe" now gives you your
  main dashboard back.
- The "Share" button is easier to read in dark mode.
- Goal pages and other reports are no longer mistaken for a subscribed dashboard with the same number. Before, opening
  such a page could update your copy of the shared dashboard in the background.
- Together with Feinwerk Dashboard Segment 0.7.1 or later, the owner's changed segments and time ranges of a widget show on
  the first opening of a subscribed dashboard.

## 1.0.2

- Subscribed dashboards are now marked in the dashboard menu: a people icon, and the owner's name ("Synced from
  …") when you point at it.
- Removing a dashboard with Matomo's own "Remove dashboard" now also ends its subscription or its shares. Before,
  a dashboard you created afterwards could be taken for the removed one.
- Clearer hint in the share dialog: everyone can enter logins; only admins also get a list of users to pick from.
- Easier to read labels in the share dialog, in light and dark mode.
- Requires PHP 8.1 or newer.

## 1.0.1

This version is for Matomo 5. Matomo 6 support comes with the next major version of the plugin.

## 1.0.0

Initial standalone release. Dashboard sharing, extracted from Feinwerk Dashboard Segment: share a
dashboard with specific users or everyone; recipients get an auto-synced, read-only copy.
Optionally carries per-widget segments when Feinwerk Dashboard Segment is installed.
