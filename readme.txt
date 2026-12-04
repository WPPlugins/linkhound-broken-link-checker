=== LinkHound - Broken Link Checker ===
Contributors: lossmanndev
Tags: broken links, broken link checker, link checker, dead links, 404
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.3.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Find and fix broken links and images. Runs on your own server and re-checks failing links before it reports them.

== Description ==

LinkHound finds broken links and images in your posts and pages, and lets you fix them from one screen.

> "My plugins focus on showing what's important and what I believe is worth seeing. They should be easy to read and easy to navigate. The advanced options are there, but the easy, lightweight side comes first, because that's what matters most for most people. The free plugin is complete, with Pro perks on top. That's it." - Oliver Lossmann, Quiet Plugins

How it works:

* **Confirmation before reporting** - a failing link is re-checked over at least 12 hours before it's marked broken, so a site that's down for five minutes doesn't show up as broken.
* **Bot-wall detection** - pages that block automated visitors (for example LinkedIn, Amazon or Cloudflare-protected pages) are marked "Couldn't verify" instead of "Broken".
* **Internal links checked without HTTP** - links to your own posts, pages and uploads are looked up directly in WordPress.

= Features =

* **Runs on your server.** No account or API key needed. LinkHound has no tracking and never contacts our servers.
* **Light on resources.** Works in small, time-limited batches in the background, pauses when the server is busy, and stores its data in its own tables.
* **Fix from one screen.** Edit a URL or unlink it everywhere it's used. Changes are saved the normal WordPress way, so where revisions are on, you can undo them.
* **Redirect detection.** See links that redirect and update them to the final URL.
* **Catches it the moment it happens.** Move a page to the trash that other pages link to, and the Pages screen tells you right away how many links just broke, with Undo to put the page back exactly as it was. A broken link to one of your own pages says why ("Old pricing is in the trash") with a one-click fix.
* **Multilingual sites.** Works with Polylang and WPML: links to translated pages and to each language's home page are checked directly, like any other link to your own site.
* **Weekly email digest.** Sent by your own site, only when there are broken links to fix. It is on by default and goes to the site's admin address. Change the address or switch it off under LinkHound > Settings.
* **Your menu, your words.** LinkHound has its own menu item (grouped under Quiet Plugins once you use two or more of them). You can also move it under Settings or Tools and call it what it does, like "Broken links" (Settings tab).

= What gets checked =

* Links in posts, pages and any public custom post type
* Links in Elementor pages, Theme Builder headers and footers, ACF fields and custom menu links
* Images and embedded iframes
* Links to your own site, always
* Links to other websites, only after you turn this on (see below)

= Checking links to other websites (off by default) =

To find out whether a link to another website still works, your server has to request that address. Because this means your site visits other sites, it is **off until you turn it on**, either with the button on the LinkHound screen or under LinkHound > Settings.

When it's on, your server requests each external link exactly as it appears in your content (the full URL, including any query string), the same way a visitor clicking it would. The website you link to receives that URL, your server's IP address, standard browser-style "Accept" headers, and a browser-style user agent that ends in "LinkHound/" and the version number. No data about your site or your visitors is added, and nothing is sent to us. You can exclude specific domains, or turn it off again, at any time.

When it's off, LinkHound never sends a request to another website:

* Links to other websites found before you turned it off are not checked again. Their old results stay in the list until the next scan removes them.
* Every check, whether from the background scan, the Recheck button or an add-on, asks first whether the address is on your own site.
* If a link to your own site redirects to another website, LinkHound stops before that hop and marks the link "Couldn't verify" with the address it redirects to.

"Never check these domains" (LinkHound > Settings) applies the moment you save it, to that domain and its subdomains:

* Links to those domains are removed from the list right away and are not indexed again.
* No request is sent to those domains from any path: the background scan (also one that is already running), the Recheck button, or an add-on.
* If any link redirects to one of those domains, LinkHound stops before that hop.

The same goes for the other choices under Settings: untick "Images" or a content type, and those links are dropped right away, not at the end of the next scan.

== External services ==

LinkHound does not use any service of ours or of a third party: no account, no API, no tracking, no update or license checks.

The only requests it sends to other servers are the link checks described above, and only after you turn on "Links to other websites". Each request goes to the website that the link in your own content points to, so there is no single service with terms or a privacy policy to link here: those are the terms and privacy policies of the sites you chose to link to. What is sent: the linked URL, your server's IP address, and the request headers named above.

The LinkHound screens contain a few ordinary links to quietplugins.com (the help page, the contact page and the Pro add-on page). They open only when you click them and are sent without a referrer.

The weekly email is sent by your own WordPress site through its normal mail setup.

== Installation ==

1. Install and activate the plugin.
2. Open **LinkHound** in the admin menu (under **Quiet Plugins** if you use more than one of them) and click **Scan now**. Links to your own site are checked right away.
3. Optional: click **Check links to other websites too** if you also want external links checked.
4. Fix broken links from the list, or wait for the weekly email.

== Frequently Asked Questions ==

= Do I need an account or API key? =

No. Everything runs on your own WordPress install.

= Will it slow down my site? =

Checks run in the background through WordPress's own scheduler, in short batches with a time limit, and pause when the server is under load.

= Why is a link "Being confirmed" and not "Broken"? =

Websites sometimes go down for a few minutes. LinkHound re-checks failing links over at least 12 hours before calling them broken. Links to your own site that return "404 Not Found" are marked broken immediately.

= What does "Couldn't verify" mean? =

Some sites (LinkedIn, Amazon, sites behind Cloudflare's bot protection) block automated visitors. The link probably works. Click it to check manually, then mark it as "Not broken" if it's fine.

= Does it send any data to you? =

No. LinkHound has no tracking or telemetry and never contacts our servers.

= Does it contact other websites? =

Only if you turn on checking of external links (it's off by default). Then your server requests each linked address to see if it still works. For example, to check a link to example.com, your server visits example.com. You can exclude domains or turn it off under LinkHound > Settings.

== Screenshots ==

1. The overview: how many links need you, and every link on your site with its status. A failing link is re-checked three times over at least 12 hours before it is marked Broken (a missing page on your own site is marked right away).
2. Fix broken links from one screen: edit the URL, unlink it, recheck it, or mark it as fine. Sites known to block automated checks are listed as "Couldn't verify" instead of "Broken".
3. Settings: choose what to scan, skip domains you don't want checked, and get a weekly email only when something is broken.

== Changelog ==

= 0.3.4 =
* New: when LinkHound is your only Quiet Plugin, it has its own item in the admin menu. With two or more, they share the Quiet Plugins menu. A place you picked yourself is kept.
* New: an "Open" link on the Plugins screen, LinkHound opens right after you activate it, and WordPress's command search (Ctrl+K) finds it, for example when you type "broken links".

= 0.3.3 =
* New: a quiet line at the bottom of LinkHound's screens, "Liked it, or not? Leave a review on WordPress.org". No notice, no timer, nothing is asked for.
* New: when GooseWatch is installed, LinkHound tells it how many links on your site start with http://, so its mixed-content result can point to them.

= 0.3.2 =
* New: links in Elementor pages (including Theme Builder headers and footers), ACF fields (URL, link, WYSIWYG and oEmbed, also in repeaters) and custom menu links are found and fixed, free. Elementor and ACF are picked up when those plugins are active.
* New: moving from Broken Link Checker? Its "exclude" list and notification email can be brought over in one click (Settings tab, only shown when its settings are on the site).
* Fix: a broken link to a page that was trashed while an older page with the same address was already in the trash now says so ("... is in the trash") with Put it back.

= 0.3.1 =
* Privacy: "Never check these domains" now applies to every request the moment it is saved. Links to those domains are removed from the list at once, a scan that is already running stops requesting them, and a redirect that leads to one of them is not followed.
* Unticking "Images" or a content type drops those links right away, not at the end of the next scan.
* The list accepts pasted addresses ("https://example.com/page" and "*.example.com" both mean example.com).
* The Settings tab is shown to administrators only.
* Uninstalling on a multisite network cleans up every site.
* Security hardening: output is escaped where it is printed, every form field is cleaned where it is read, and no database query contains a variable.

Older versions: see changelog.txt in the plugin folder.
