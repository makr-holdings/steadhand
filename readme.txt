=== Steadhand – Secure AI Agent Access for WordPress ===
Contributors: makrholdings
Tags: mcp, ai, security, agents, audit-log
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.7.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Lets AI agents work on your WordPress site over MCP, with least-privilege agent users, guardrails on writes and a change log with undo.

== Description ==

Steadhand runs in production on its maintainers' two sites. It has had an internal security review but no outside one yet.

Steadhand is an MCP server that lets an AI agent work on your WordPress site without an administrator's account. Every write is checked before it runs and recorded in a change log, and changes to post text, terms and featured images can be undone.

= Least-privilege agent users =

Each agent is a user whose only role is the agent role. An administrator turns on only the capabilities the agent needs. The Agents screen gives each agent up to 10 connections (Application Passwords). Each is named in the change log and revocable alone. An agent cannot sign in with a password, and its credentials work only at the Steadhand endpoint.

= Guardrails on every write =

Built-in checks refuse a write before it runs, with a message the agent can act on, when:

* the content is over 256 KB, has more than 2,000 blocks, nests deeper than 20 levels, is not valid UTF-8 or has malformed block comments
* the agent makes more than 30 writes in a minute (the default), more than 1,000 writes in a day (the default, uploads included), or more than 100 uploads in a day
* another user has the post open in the block editor

Block comments are checked for structure only. No check rewrites content.

The Guardrails screen under Steadhand lists these built-in rules with their current limits. It does not list rules that other plugins add: those run only when an agent's write reaches the guardrail step. It also has presets, optional guardrails an administrator can turn on or off. The first preset, on by default, refuses option names that start with rank-math, rankmath or rank_math. The second, Color slugs, also on by default, refuses a core block that names a text, background, border or overlay color, or a gradient, slug the site's palette does not have. It checks five attributes of core blocks only. Rank Math's main settings are structured data that Steadhand already refuses, so the preset matters for Rank Math's plain-text options, and only when another plugin adds them to the allowlist.

= A change log with undo =

Every write, and every refused or failed call that reaches Steadhand's checks, is logged (refused calls are limited: past 60 a minute, and past 1,000 in a day, they are counted in a marker row or dropped, not stored) with the time, the connection name, the tool, the post ID, the result and the input. Secrets are masked where possible. A call that WordPress rejects as malformed before Steadhand's checks run is not logged. An administrator with no agent role can undo a change from its log entry. An agent can undo its own change to post text, terms or a featured image with steadhand-undo-change. An undo is refused if the content has changed since. Undoing a text change needs the site to keep WordPress revisions, and works only for the newest change to that post.

= What an agent can do =

Read:

* Site details and what the agent may do
* Posts and pages, except the trash, with their blocks and rendered HTML
* Terms, and menus
* Media library items
* Diagnostics, such as recent PHP errors
* The agent's own change log entries
* The site title and the tagline, with the settings and publish capabilities

Write:

* Create posts and pages, as drafts unless the agent may publish
* Edit drafts of any author, and published posts when the agent may publish
* Edit individual blocks of a post, by path
* Set a post's terms, from terms that already exist
* Upload a JPEG or PNG image and set a featured image, with the media capability. Uploads are public at once.
* Undo its own change to post text, terms or a featured image
* Move a post or page to the trash and restore one it trashed, with the trash capability. It cannot delete permanently.
* Add, rename, move, hide and show items of a classic menu, with the menus and publish capabilities. It cannot delete an item or a menu, or change where a theme shows a menu.
* Change the site title and the tagline, with the settings and publish capabilities. It cannot change any other option, create an option or delete one.

= What an agent can never do while Steadhand is active =

* Use the REST API, XML-RPC or wp-admin. Its credentials work only at the Steadhand endpoint.
* Sign in with a password.
* Manage users, roles or plugins, change a setting other than the site title and tagline, delete a post or page permanently, or run PHP, SQL or shell commands. No tool does these.
* Publish, schedule or make content private, unless an administrator turns on the publish capability for it. It is off by default.
* Change a menu, unless an administrator turns on the menus capability and the publish capability. Both are off by default. A menu change is live on the public site at once.
* Change the site title or tagline, unless an administrator turns on the settings capability and the publish capability. Both are off by default. The change is live on every page at once.
* Trash a post or page, or restore one, unless an administrator turns on the trash capability. It is off by default. WordPress itself deletes a trashed post for good after the site's trash period.
* Connect with any account that holds a role besides the agent role, such as an administrator.

= Requirements =

WordPress 6.9 or later, PHP 8.1 or later, the MCP Adapter plugin version 0.7.2 or later, and HTTPS, which Application Passwords need.

Steadhand makes no calls to AI providers and sends no telemetry.

== Installation ==

1. Install and activate the MCP Adapter plugin.
2. Install and activate Steadhand. WordPress will not activate it until the MCP Adapter is active. If the adapter is missing, or older than 0.7.2, Steadhand shows a notice and offers no tools.
3. In wp-admin, go to Steadhand, then Agents, and choose Add agent. Enter a username, tick the capabilities the agent may use, and enter a connection name for its first Application Password. The connection name appears in the change log. Use a new user for the agent, not an administrator account.
4. Copy the Application Password when it is shown, with the connection command printed below it. It is shown once and cannot be shown again. If it is lost, revoke it and add another on the Agents screen.
5. In your MCP client, add a server at https://your-site.example/wp-json/steadhand/mcp, using your site's address. Use HTTP Basic authentication, with the agent's username and the Application Password.
6. Ask the client to call steadhand-get-site-info. It returns the site name, its address and what the agent may do, which confirms the connection.

== Frequently Asked Questions ==

= Why does an agent need its own user? =

A WordPress user is the unit that Steadhand grants, logs and revokes. Each agent has its own capabilities, connections and entries in the change log.

= Can I connect with my administrator account? =

No. Only a user whose only role is the agent role can connect. Create an agent on the Agents screen instead. Do not give the agent role to a person's account, because that account's Application Passwords then stop working everywhere.

= What can an agent change by default? =

Drafts. A new agent can read content, create drafts, edit drafts of any author and set their terms. It cannot publish until an administrator turns on the publish capability, and it cannot upload images or set featured images until an administrator turns on the media capability. It cannot change menus, settings, users or plugins, and no tool deletes a post or page. Trashing a post or page, or restoring one it trashed, needs the trash capability, which is off until an administrator turns it on. Restoring a draft also needs the drafts capability. A sticky post, the front page and the posts page cannot be trashed.

= Can an agent publish? =

Not by default. An administrator can turn on the publish capability for one agent. The agent can then publish drafts, schedule posts, make posts private and edit published posts. The Agents screen warns that this changes the public site.

= How does undo work? =

The agent calls steadhand-undo-change with the entry ID, which steadhand-get-change-log returns. Four kinds of change can be undone: post text changed by steadhand-update-post or steadhand-edit-blocks, terms changed by steadhand-set-post-terms, and featured images changed by steadhand-set-featured-image. The earlier state is restored only if the content still matches the state the change left. Otherwise the undo is refused and nothing changes. A post text change that also sets status, slug or date cannot be undone. Creating a post and uploading an image cannot be undone yet.

= How long is the change log kept? =

Thirty days by default. Old entries are removed when new entries are written, in batches, so a site that is rarely written to can keep them longer.

= A tool stopped working after I updated Steadhand. What should I do? =

Reconnect the Steadhand server in your MCP client, or start a new session. A client reads the list of tools and their schemas when it connects, and many clients keep that list until they reconnect. After an update, a client that connected earlier does not see new tools, and it may reject a result that has a field the old schema does not list. Nothing is wrong on the site. If a write tool fails this way, the change was already made, so check the change log before you run it again.

= What happens when I deactivate Steadhand? =

The access rules stop while Steadhand is inactive. Agent users and their Application Passwords remain, and their Application Passwords work as ordinary low-privilege credentials on the REST API and XML-RPC until they are revoked. To take a site out of service, disable the agents on the Agents screen while Steadhand is active, which revokes their connections, or uninstall Steadhand. Uninstalling removes the agent role and the change log, and revokes the Application Passwords of accounts whose only role was the agent role. It never deletes users. On a multisite network, uninstall cleans up only the site it runs on, so before you delete Steadhand, revoke the Application Passwords of users who hold the agent role only on other sites.

= Does it work on multisite? =

No, not in this version. Steadhand supports single sites only: on a multisite network it does not connect, its endpoint refuses every user, and agent credentials are refused only on the sites where Steadhand is active, so network-activate it to refuse them on every site.

= Does Steadhand send my content to an AI service? =

No. Steadhand never calls an AI provider and stores no AI keys. Content leaves the site only when an agent reads it through its MCP client, and what the client does with it depends on that client.

== Changelog ==

= 0.7.0 =
* New guardrail preset: Color slugs, on by default. A post write is refused when a core block names a background, text, border or overlay color, or a gradient, that the site's palette does not have. Nothing is rewritten, and the refusal lists as many valid slugs as fit.
* A slug the post already has is not refused, so a post that holds an old slug can still be edited.
* You can turn the preset off on the Guardrails screen.

= 0.6.0 =
* New tool: steadhand-get-option reads the site title or the tagline as plain text, so an agent can read the value before it changes it. It needs the settings, read and publish capabilities, the same three as steadhand-update-option, and it reads no other option. It changes nothing.
* An option that a site adds through the steadhand_allowed_options filter can now be read as well as changed. Do not add an option that holds a secret.
* The description no longer opens with the pre-release warning. Steadhand runs in production on its maintainers' two sites, and has had an internal security review but no outside one yet.

= 0.5.12 =
* Security: get-rendered admits at most 10 navigation blocks in one render, judges a parent block once and not once per child, and limits each agent to 30 calls a minute. The new filter steadhand_render_limit_per_minute tunes the limit from 1 to 600.
* Security: an agent's refused calls are stored in the change log up to 1,000 in any 24 hours. Past that they are counted in one marker row and not stored.
* Security: a guardrail add-on whose registration throws now refuses every agent write in that request. Before, writes went on with fewer rules. An add-on that must not stop writes has to catch its own exceptions.
* Security: a refused call no longer cleans the cache of the post it names. get-diagnostics masks more secrets, paths, the database name and a custom table prefix. upload-media checks the PNG and JPEG container, and refuses a JPEG with data after its end marker.
* Security: update-post keeps the slug of a pending post when the call sends no slug.

= 0.5.11 =
* Security: a draft, pending or auto-draft post that the public site shows through other pages now needs steadhand_publish to change: one that a published menu item links to, one with a published, scheduled or private page under it, and the site's posts page. WordPress prints such a draft's title in menus, breadcrumbs or the page title, so a draft-only agent could change public text.
* Security: create-post and update-post refuse a control character that WordPress removes on save, which could hide a block comment from the content rules. update-menu refuses a title with an entity that a later save of the menu would decode into markup.
* Security: get-rendered runs at most 10 loop blocks and 60 listing blocks in one render, and a refused call stores at most 2 KB of its input in the change log.
* Security: a capability check made with a post or comment object is answered for that object's own ID; undo-change makes fresh only the post of the caller's own entry; upload-media keeps backslashes; get-diagnostics shortens a path inside a stream wrapper.
* Changed: a draft-only agent can no longer edit a draft parent of a live page, a draft a published menu links to, or a draft posts page.

= 0.5.10 =
* Security: get-rendered confirms each image of a dynamic gallery against its whole stored row, caption included, and omits a gallery with an image that cannot be confirmed. Before, an image or caption was printed from the object cache. On WordPress 6.9, which has no dynamic gallery, a gallery marked as dynamic is omitted.
* Security: inside a Steadhand call, a database read that a filter blanks no longer returns the rows of an earlier statement. Before, that could make WordPress's slug loop run without end, or store a trash marker as a post's slug. Known limits are in CHANGELOG.md.
* Security: the post meta and comment capabilities are refused for an agent inside a Steadhand call when the post or comment they name cannot be read.

= 0.5.9 =
* Added: a database read that did not run cleanly writes one line to the PHP error log, naming the reason and the calling class and method, and nothing else. The steadhand_log_failed_reads filter switches it off.
* Changed: list-posts, list-media and the change-log screen confirm a page's posts against their stored rows in one database statement, not one per row.
* Changed: create-post, update-post and edit-blocks warn when another plugin raised a save from a draft-like status to a live status that the call did not ask for.
* Changed: get-rendered makes a dynamic gallery's post fresh before it checks it, and omits the gallery when that cannot be done.
* Security: repairing an Application Password saved without a UUID, and adding or revoking one, no longer writes back a password that was already removed.
* Fixed: update-post no longer writes a title to a page whose template the active theme does not have when a read inside the check fails. The call is refused and nothing is written.
* Security: a save that WordPress made at a draft-like status (pending, draft or auto-draft) and that another plugin raises to a live status (publish, future or private) is now checked against the other posts of its type, as a save at that status would be. Before, WordPress made no uniqueness check for it and Steadhand did not check it either, so the post could be stored live with a slug another live post of the type already had. The stored slug is the one WordPress gives a published post, and a check that cannot be verified takes the fallback a live save takes (the slug kept, or the post held to draft, as a steadhand_update_partial result). A plugin that raises the status at PHP_INT_MAX after Steadhand's guard is not seen (SPEC, known limit (h)).
* Security: a live save's slug is also checked during the write, against every answer WordPress gives for the save, each one attributed to that save: Steadhand records the answers and changes nothing on a site without the call pattern in known limit (g) of the SPEC, and a nested save of another post, or of the same post, keeps its own answers. A callback that removes the slug filters before the write refuses the save; one that removes them during the write makes the save partial. When that answer cannot be verified, the save keeps the slug it checked before the write, or the post's stored slug, or holds the post as a draft, and returns steadhand_update_partial with a message that says which. A create that falls back names the new post's ID in its message, and its change-log row names the same post. A trash rollback whose write fails returns steadhand_update_failed when the post comes back as it was, and steadhand_update_partial, naming the stored status and slug, when it comes back changed. A restore that keeps a real name deletes the stale desired slug. Known limits are in the slug rule in docs/SPEC.md.
* Security: a save that stores a slug on a live status (publish, future or private) is checked against the other posts before it is written. That covers update-post with a slug, a draft or pending post taken to a live status, restore-post to a live status, and create-post with a live status. WordPress makes a live slug unique with its own read, and a failed read counts as "the slug is free", so a published post could take a slug another published post uses, with no warning. Now Steadhand checks WordPress's own answer with its own read and refuses the save with steadhand_refused_slug_unchecked (409, nothing changed, try again) when it cannot. A healthy save is stored as before, with WordPress's suffix, and a title-only edit of a live post is not checked.
* Changed: the Agents screen's Claude Code command names the connector after the site's address (for example steadhand-example-com), so two sites connected to one client get two connectors. The local bin/create-agent.sh prints the name steadhand-local. A connector already added as steadhand keeps working; one added with the new command has the new name in its tool names.
* Security: a draft, pending or auto-draft post that WordPress may publish with a Customizer change needs steadhand_publish, not only steadhand_write_drafts, to be updated, trashed or restored. That covers a post that a Customizer changeset marks or lists for publishing, and, while more than 100 unpublished changesets exist, every draft, pending or auto-draft post. A draft, pending or auto-draft child page that is such a post counts as live for its parent's address, so changing the parent's slug, trashing it or restoring it needs steadhand_publish too. WordPress may publish such a post with the Customizer changeset, with no person opening it.
* Security: the live-children check refuses when the database read of a page's children fails or does not run. Before, a failed read was taken as "no children". The two Customizer reads above refuse in the same cases.
* Security: a draft, pending or auto-draft post's slug now holds when the database read behind the slug rule fails. Before, a failed read was taken as "the slug is free", so a draft could keep a slug a published post uses. A save that stores a slug on a live status is checked the same way, see the live-status bullet above.
* Security: the trash writer reads the front page, posts page, privacy policy page, sticky posts and attachment-pages options from the database as well as through WordPress, and steadhand/trash-post refuses when that read fails (steadhand_update_failed, or steadhand_refused_live_children when the walk cannot read the stored option rows). Before, a failed read was taken as "not the front page", "not sticky" and "attachment pages off". A protected page or a sticky post that only the database row names is refused too.
* Security: a slug change (steadhand/update-post) or a restore (steadhand/restore-post) of any page, or other hierarchical post, by an agent without steadhand_publish is refused (steadhand_refused_live_children) when the stored option rows cannot be read, whether the post has children or not. A restore to draft or pending by an agent with steadhand_publish is refused with steadhand_update_failed when neither the slug nor the stored option rows can be checked. Before, a failed read was taken as "attachment pages off", so a child attachment's address could move unchecked.
* Security: the edit lock refuses a write when Steadhand cannot read the lock from the database. Before, a failed read was taken as no lock, so a write could go through over a post someone was editing. The lock is now also read directly from the database, and a lock held by another user in either read blocks. A lock hidden by a get_post_metadata filter or a stale cache is now seen, so a plugin that hides the lock meta no longer exempts agents. The administrator's undo refuses in the same cases.
* Security: the term checks of set-post-terms and undo-change, and of the administrator's undo, read a post's terms and their count from the database with checked reads, and refuse when a read fails (steadhand_error, nothing written). Before, a failed count was taken as zero, so the 500-term guard was skipped, and a failed read of the terms was taken as no terms, so an add could drop the post's real terms. The IDs WordPress reports are checked against the stored rows, and a disagreement refuses the call with nothing written (steadhand_refused_terms_disagree). get-post-terms returns steadhand_error only when its count read fails.
* Security: the change-log and snapshot reads are checked reads. A read that did not run cleanly, or returned a row other than the one asked for, is never used: the row is treated as not found. Before, a read that a query filter or a not-ready connection blanked could return the previous query's rows. A count that cannot be read now refuses the write, and an agent's undo is refused before any write when its entry cannot be read where the edit lock is checked, so the lock always applies to the post the undo changes. An unreadable refusal count stores the refusal without a marker row.
* Security: agent identity fails closed when a user's meta cannot be read. When Steadhand cannot tell from a user object whether the user holds the agent role (on a single site the object has no roles; on a network the cached maps show no agent role), it reads the stored capability maps with a checked read. If that read fails, or a stored map holds the agent role or is not a map, the user is treated as holding the agent role and Lockdown locks it (on a network, except a super admin, as before). Before, a failed read of a user's meta was taken as a user with no roles, so an agent's password sign-in could go through during that request. The grant guard reads the stored rows with a checked read, and refuses the write when it cannot read them.
* Security: the per-agent IP allowlist reads the stored list from the database with a checked read. Before, the list came from the user meta cache: when a failed load left the cache without the list, the agent was read as having no list, so every address was allowed for that request. A failed read of the list now refuses the agent from every address while the read fails. A get_user_metadata filter no longer changes the list, which is read from the database. A save whose read-back cannot be read is read again, and when it still cannot be read, the agent is given the unreadable value, even if the list had landed, so it is refused until the list is saved again.
* Security: the media rule reads an attachment's parent from the database with a checked read, and an attachment whose parent cannot be read is refused while the read fails. Before, a failed read was taken as "the parent no longer exists", so an attachment of a trashed post, or of a post of a type the agent may not read, could be returned for that request. A read that fails, or that returns another post's row, refuses the attachment.
* Security: the per-object read checks refuse a post that a read returns in place of the one asked for. PostReader::readable_post(), MediaReader::readable_attachment(), the block navigation read of get-menu, the fresh read the write tools use, and the capability mappings (read_post, edit_post, publish_post, delete_post, and the post meta capabilities) now refuse a post with another ID as they refuse a missing post, so get-post and the other tools refuse the post asked for, and get-rendered renders nothing of a gallery image the agent may not read. Before, a read that a query filter blanked could return the previous query's row, so a refused post could be read as another, readable post, and its data was used.
* Security: the per-object read checks compare a cached post object with its stored row: ID, type, status, parent, author, modified date and password. When they match, the cached object is used. When the row is read cleanly and they differ, the post is built from the stored row and the rules apply to it, while the capability check still reads the cached object, so both must allow the read; the cache is not changed. A row that cannot be read refuses the post. The block navigation read refuses a mismatch, and the fresh read (FreshPost::read()) makes the post fresh first and compares every core column. Before, a post object cached with only its ID took WordPress's defaults (type post, status publish, author 0), so a trashed post or an attachment could be read as a published post, and an update-post with a title could be stored over a trashed post, with its content emptied, its status set to publish and its author set to 0, when a query filter had blanked the reads that filled the cache.
* Security: update-menu confirms a menu item against its stored row: the writer and the read back refuse an item that differs from its row or whose row cannot be read, and the permission check uses the stored row. A child item that cannot be confirmed counts as visible, so its parent is not hidden. Before, a rename could store field values from a cached object that did not match the row.
* Security: get-rendered confirms the navigation menu a navigation block names against its stored row, every core column, and leaves the block out when the menu differs from its row or the row cannot be read. Before, a cached object that said published could render a draft menu, and a failed read could render another menu in its place.
* Security: get-rendered confirms the menu WordPress falls back to for a navigation block that names none and has no inner blocks, and leaves the block out when that menu is not a published navigation menu that matches its stored row. Before, a menu set back to draft could still render from the cache.
* Security: get-rendered no longer prints a post, page, synced pattern or template part that was set back to draft while the caches still said published: the queries WordPress makes during a render skip the query cache, and a synced pattern is confirmed against its stored row.
* Security: the media rule decides an attachment's parent from its stored row, never from a cached object alone, so a default-valued object cached under the parent's ID is not trusted. A parent whose status is stored as Trash in other letter case is refused, as list-media's SQL refuses it.
* Security: the write tools confirm the post they read back for the result against its stored row, and report a partial result when they cannot, so a result never carries another post's data.
* Security: update-menu refuses a change when an item's parent link cannot be read, and refuses a hide when its child items cannot be read, where a failed read was taken as top level or as no children. update-post confirms the reads it makes after a write. The menu comment capability checks that it got the comment and the post it asked for.
* Security: undo, by an agent or an administrator, confirms the post and the revisions it restores against their stored rows, and snapshots do the same; set-post-terms checks that each term read is the term asked for.
* Changed: the slug warning for a taken slug now also says that Steadhand could not check it.
* Fixed: restore-post no longer refuses an agent that holds steadhand_publish when the restored page has a live child. It is refused, as before, without steadhand_publish. A restore to draft or pending that cannot check the page's slug while it has a published child is refused before the write and the page stays in the trash; if the slug is lost during the write, the call says an administrator should set it.
* Security: a user or post object read from the cache is used only for the ID asked for, and a failed read is never taken as no agent, no content or no table, and revoke, disable and delete never take a failed read of the stored Application Passwords as none. Uninstall takes the agent role out of a stored map that it can read. For a user whose object does not list the agent role, it deletes the user's passwords only when that stored map holds nothing but the agent role and Steadhand capabilities; for a user whose object lists the agent role as its only role, it deletes them as before. A map that cannot be read is left alone. Revoke, disable and delete refuse when the stored Application Passwords cannot be read, and delete a stored password value that is not a list. The change-log screen and the Agents screen refuse or say so when a read fails.
* Security: reads before a write are confirmed against the stored row. The post's own cache entries are deleted before a write, so an entry that holds another post's object is removed. update-post confirms the row before it decides a change, a revision, the page-template check and the post-save check, and a row that cannot be confirmed refuses the call before any write (a row that fails in execute() after the before-revision was saved leaves that revision in place; a failed read inside the revision step itself does not refuse the call, and the write goes ahead with a warning that no revision could be saved). During a Steadhand call, a user with no roles whose stored capability map holds the agent role, or whose map cannot be read, is refused the mapped post capabilities; outside a Steadhand call the mapping does not run. A menu item's parent link is read under the exact meta key, and a rename that changed nothing reports no change when its read back fails. list-media compares a parent's type exactly, as the single read does.
* Security: the Agents screen and the agent handler read an agent's Application Passwords with a checked read. A failed read refuses the connection limit check and enable (connections_unreadable), and the screen says the connections could not be read instead of that the agent has none. A stored password row that is damaged (a list with an item that is not an array, or a value that is not a list) is deleted by disable or delete for a dedicated agent only (never a person's), and a checked read confirms it is gone. Term IDs are confirmed against their stored term rows in one checked read before assignment, so a term deleted from the database while still in the object cache is refused as not a term, and a failed read refuses the call. The orphan mark that update-menu decides on is read with a checked read. With the links unreadable every item counts as an orphan, so show, move, add under a parent and hide of a parent are refused; rename, hiding a leaf and adding at the top level go ahead, as before. The navigation link check makes the cached post fresh before it decides, so it agrees with the object core renders. A slug fault's message names the slug the post has now, and says the slug was checked before the save only when that is the slug Steadhand set. A damaged stored connections row (a value that is not a list, or a list with an item that is not an array) refuses add password and enable with connections_damaged until disable or revoke all removes it. A connection saved without a UUID is repaired through core's reader, as WordPress does, when the agent's detail view is opened by a viewer who may edit the agent, and when it is revoked.

= 0.5.8 =
* Security: redaction now masks the values of sensitive keys in var_dump output, and a quoted value on the line after a sensitive key.
* Fixed: update-menu warns when a hide leaves an item that show cannot restore, and when a call changes the menu without a record of the state before it.
* Fixed: update-menu refuses a call whose item, or for a move a row whose order the move changes, changed after its snapshot, with nothing written.
* Fixed: update-menu gives the same generic refusal to every agent while the cache invalidation is suspended.

= 0.5.7 =
* Changed: Steadhand now requires MCP Adapter 0.7.2 or later. With an older one it shows a notice and offers no tools.
* Fixed: update-menu refuses every operation, including a custom link add, before any menu item is written while the object cache invalidation is suspended.
* Security: the change log of a refused update-option call keeps only the option, value and expected keys; a value or expected that is not a string, or belongs to a name not allowed, is a fixed marker.

= 0.5.6 =
* Added: the change log names the option an update-option entry changed (object_name in get-change-log, and the admin screen).
* Security: a refused update-option call that names an option not on the allowlist keeps a fixed marker in place of value and expected in the change log, not the sent value.

= 0.5.5 =
* Security: update-menu reads each menu item's parent link and orphan mark from the database before it decides on them or writes, so a change made behind the object cache is seen.
* Security: update-menu show of a post link applies the same rule as add: the post must also be readable by the agent and of an allowed type, not only published.
* Security: update-menu add repeats its full check right before it publishes the new item, so a post the agent can no longer read, or a capability it lost, leaves the item hidden.

= 0.5.4 =
* Security: trash-post reads the front page, posts page, privacy policy page, sticky posts and attachment-page settings from the database before its checks. The writer of update-post, edit-blocks, restore-post and the undo of a text change reloads the attachment-pages setting once, when its live-children check runs; a trash reloads it twice. The permission checks read the cached value and the writer's check decides. A write that reaches neither check reads nothing extra. The undo of a featured image, and set-featured-image, also read the image's parent from the database, so a trashed parent is refused.
* Security: get-rendered limits the comments, pages and archive rows that one block prints to 100 each (with threaded comments, 100 top-level comments; their replies still print), and a terms query renders only the terms its perPage asks for (1 to 100; any other value omits the block). Categories still list every term of an allowed taxonomy.
* Security: update-menu reads the post or term a menu item links to from the database before it shows the item, renames it to an empty title, or adds it, and leaves a new item hidden if its post is no longer published. A parent with a published child in the same menu cannot be hidden; the children are read from the database.

= 0.5.3 =
* Security: a navigation link or submenu that names a post by ID is omitted from get-rendered unless the agent may read that post, so its presence no longer shows whether a published post with that ID exists.
* Security: a post navigation link with a taxonomy outside the allowlist is omitted from get-rendered, so it no longer shows the neighbouring posts that share a term in that taxonomy.
* Security: get-rendered caps a query loop block at 100 posts, so one block can no longer load and render every post on the site. A perPage of 0 or none uses the site's posts_per_page setting, capped the same way.
* Security: get-rendered omits a latest-posts block whose postsToShow is not a number from 1 to 100, so one block can no longer load every post on the site.
* Security: a guarded block nested inside a navigation or widget-group block no longer runs its code or its inner blocks in get-rendered, and bindings on navigation links and submenus are no longer processed; before, its output was dropped but its code ran.
* Security: get-rendered does not run a loop block nested inside another loop block, nor query pagination, query total, query no-results, page list, latest comments, categories, tag cloud, archives, navigation, comments pagination or a dynamic gallery inside a loop. Loops side by side are not limited.
* Hardening: get-rendered omits a dynamic gallery unless its source is core/attached-media and the post it reads from is one the agent may read, including when a plugin supplies the gallery's post context. No disclosure was found in core.

= 0.5.2 =
* Fixed: block markup is read the way WordPress 7.2 reads it. Content that core reads as different blocks, such as a `-->` inside a block's JSON attributes, is refused by every write that could store it, and edit-blocks refuses a stored post that core reads differently.
* Fixed: text that WordPress's save filters remove entirely is refused, not stored. edit-blocks no longer succeeds while storing only separators. update-post and create-post no longer store an empty title, excerpt or content when the filters removed everything sent for it (a title of <script>x</script> is saved empty on WordPress 7.2). An empty excerpt or content sent on purpose still clears the field.
* Fixed: the content-modified-on-save warning says that WordPress filtered the markup, which may remove a tag or attribute or only rewrite the markup in its own form.
* Tested with WordPress 7.2. CI also runs WordPress 6.9.
* Security: the dev build names this repository as its update URI, so WordPress.org offers no update for the Steadhand slug. The WordPress.org build does not carry that line.
* Security: on a multisite network, an agent's role on any site locks that agent on every site, and Steadhand does not connect there.
* Security: update-menu no longer returns the title or address of a trashed, missing or filtered-out linked page or term for an item get-menu does not list. Such an item returns only its own stored label and no address.
* Security: a draft, pending or auto-draft post no longer keeps a slug that another post of its type uses (in any status). For a page, it is also checked against posts and other public post types that are not hierarchical, so a draft page cannot take a live post's address. The post gets the slug WordPress would give a published post, and the call warns. A slug can take more than one suffix (for example x-2-2). Drafts that already had a clashing slug are not changed, and a call that sends no slug changes none.
* Security: a draft-only agent can no longer change or trash a post that was published after the agent's check. Every post write checks the agent again on the post as it is read just before the write, and refuses a changed post. A refused call saves no revision, and writes are refused while a plugin has suspended cache invalidation.
* Security: a draft-only agent can no longer change the slug of, trash or restore a draft or pending page that has a published child page, because that would change the child's address. The call is refused unless the agent holds steadhand_publish. Any save by such an agent of a draft or pending page with a published child page now keeps the page's slug. Before, WordPress cleared the slug when the page was or became pending, and that moved the child's address.
* Security: steadhand-get-rendered omits more blocks that could show data an agent may not read: navigation blocks naming a menu that is not a published navigation menu (also through navigationMenuId), term blocks for taxonomies that are not on the allowlist, query loops, lists of posts, archives and pages, and latest comments for post types that are not on the allowlist, the calendar block, and the comment forms of legacy comments and comment blocks (including their logout link). Rendering no longer creates a navigation menu or stores the calendar option.
* Security: redaction masks more secret shapes in logs and tool output: escaped-quote JSON, unquoted values with commas, Basic tokens of letters with an upper-case letter, longer or digit-led key names, compound key names such as passcode, and database users and hosts in quotes or without quotes.
* Security: each agent is limited to 1,000 writes in any rolling 24 hours, uploads included. A site can change the limit with a filter, but cannot turn it off.

= 0.5.1 =
* steadhand-update-menu reports an item's order as steadhand-get-menu does: the position the item is listed at, not the stored menu order.
* steadhand-get-menu has a new field, movable. It is false when a classic menu's stored order means a move may be refused, until an administrator saves the menu in Appearance > Menus. It is always false for block navigation. Reconnect your MCP client after this update.

= 0.5.0 =
* New tool: steadhand-update-menu adds, renames, moves, hides and shows the items of a classic navigation menu. It never deletes an item or a menu. It needs the menus capability and the publish capability, and the menus capability is off by default.
* New tool: steadhand-update-option sets the site title or the tagline as plain text. No other option can be changed. It needs the settings capability and the publish capability, and the settings capability is off by default.
* steadhand-get-menu also returns hidden menu items, and every item has a hidden field. Reconnect your MCP client after this update.
* A Guardrails screen lists the rules that are always on, and has one preset, Rank Math options, which is on by default.
* An administrator can limit an agent to a list of IP addresses and ranges on the Agents screen. While the list has entries, the agent's Application Passwords work only from an address on it. Off by default. Behind a reverse proxy, read the notes in the README before you rely on the list.

= 0.4.0 =
* New tools: steadhand-trash-post moves a post or page to the trash, and steadhand-restore-post restores one that the same agent trashed. Both need the trash capability, which is off by default. Neither deletes permanently.
* The Agents screen offers the trash capability.
* A sticky post, the front page, the posts page and the privacy policy page cannot be trashed. Trashing is refused on a site that deletes trashed posts at once.
* The description opens with a pre-release warning.

= 0.3.2 =
* An agent can be disabled, enabled again, or deleted on its page. Disabling revokes every connection and keeps the user, its drafts and its change log entries. Deleting is offered only when no content is attributed to the agent.
* An agent's page shows how to connect an MCP client, and a new connection's password comes with the finished command for Claude Code.
* The list of agents shows each agent's status.
* Creating an agent with Connect unticked is refused, and so is adding a connection to a disabled agent.

= 0.3.1 =
* The Agents screen has a list of agents, a page for each agent, and an add form.
* Creating an agent sets its capabilities on the form.
* Revoking a connection, or saving an agent's capabilities, returns to that agent's page.

= 0.3.0 =
* An Agents screen under Steadhand, to create agents, manage their connections and set their capabilities.
* A change log screen under Steadhand, with filters and a view of each entry's change.
* Undo for changes to post text, terms and featured images, for agents (steadhand-undo-change) and for administrators (an Undo button on the entry).
* Changes to terms and featured images are now recorded so that they can be undone.

= 0.2.1 =
* Security fix: an error raised during a permission check, including one raised by another plugin, no longer reaches the agent. The call is refused.
* Refusals over MCP now end with an error code, such as steadhand_forbidden.
* Fixed: the refusal for a non-draft status sent without publish permission now says that nothing was saved.
* Fixed: new drafts have a modified date in the create-post and update-post output.

= 0.2.0 =
* Write tools: create posts, update posts, edit blocks, set post terms, upload images and set featured images.
* A change log of every refused, failed and written call, and a tool that returns an agent's own entries.
* Guardrails on every write: content size and nesting, block comment structure, write and upload rate limits, and an edit lock for posts open in the block editor.
* Post text changes save a WordPress revision of the earlier text.

= 0.1.0 =
* First build, for internal testing. It is read-only: agents connect with Application Passwords and read posts, blocks, rendered content, terms, menus, media and diagnostics.
* Agent users with their own role. Agent credentials are refused everywhere except the Steadhand endpoint.

The full changelog is in CHANGELOG.md in the plugin folder.

== Upgrade Notice ==

= 0.7.0 =
Adds the Color slugs guardrail preset, on by default: a post write that names a color slug the site does not have is now refused. Turn it off on the Guardrails screen if you do not want it.

= 0.6.0 =
Adds steadhand-get-option, which reads the site title or the tagline. Reconnect your MCP client after the update so it sees the new tool.

= 0.5.12 =
Security release. get-rendered has a navigation budget and a per-minute limit, stored refusals have a daily cap, and a guardrail add-on that fails to register now refuses writes. upload-media refuses a JPEG with data after its end marker. Update now.

= 0.5.11 =
Security release. A draft that the public site shows through a menu, a page under it or the posts page setting now needs steadhand_publish to change, and several input and output checks are stricter. Update now.

= 0.5.10 =
Security release. get-rendered confirms a dynamic gallery's images against their stored rows, and a database read that a filter blanks no longer returns an earlier statement's rows inside a Steadhand call. Update now.

= 0.5.9 =
Security release. Steadhand now checks what it reads from the database and the object cache before it decides, and no longer takes a failed read as "nothing there": in most cases it refuses the call. Slug, trash, menu, media, undo and agent checks are stricter. Update now.

= 0.5.8 =
Security release. Redaction now masks secrets in var_dump output in the change log and in the error log lines the diagnostics tool returns. Fixes to update-menu. Update now.

= 0.5.7 =
Security release. Requires MCP Adapter 0.7.2 or later: update the MCP Adapter first, or Steadhand will offer no tools. The change log of a refused update-option call keeps only the tool's own keys. Update now.

= 0.5.6 =
Security release. A refused update-option call no longer keeps the sent value in the change log when the option is not on the allowlist, and the change log now names the option an entry changed. Update now.

= 0.5.5 =
Security release. The menu tool now checks current data, and applies the same rule to a linked post, whenever it adds, shows, hides or moves an item. Update now.

= 0.5.4 =
Security release. More limits on the lists the get-rendered tool prints, and the trash, featured-image and menu tools now check current data before they write. Update now.

= 0.5.3 =
Security release. More limits on what the get-rendered tool can read and load when it renders blocks. Update now.

= 0.5.2 =
Security release. Fixes from an internal security review, and a new limit of 1,000 writes per agent in any 24 hours. Steadhand refuses every connection on a multisite network. Works with WordPress 7.2. Update now.

= 0.5.1 =
Fixes the order that the menu tool reports, and adds a movable field to steadhand-get-menu. Reconnect your MCP client after updating.

= 0.5.0 =
Adds menu and site title tools, a Guardrails screen and an IP allowlist for agents, all off by default. Reconnect your MCP client after updating.

= 0.4.0 =
Adds trash and restore tools for agents, behind a capability that is off by default.

= 0.3.2 =
Adds disable, enable and delete for agents, and connection instructions on the Agents screen.

= 0.3.1 =
The Agents screen is reworked into a list, a page for each agent and an add form. Creating an agent now sets its capabilities on the form.
