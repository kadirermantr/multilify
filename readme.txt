=== Multilify ===
Contributors: kadirerman
Tags: multilingual, translation, language, i18n, localization
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.10.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Make your WordPress site multilingual without copying posts. Each translation lives in the original post, with its own address.

== Description ==

Multilify keeps every translation inside the post it translates. There is no copy per language to keep in sync: one post, and an address for each language.

* `example.com/hello/` is the original
* `example.com/de/hallo/` and `example.com/es/hola/` are the same post in German and Spanish

= What it does =

* Unlimited languages, each with its own address prefix
* A slug of its own for every language, nested pages included
* hreflang tags with x-default, a `lang` attribute that follows the page, and a sitemap for each language
* One Translations box on the post, in the block and the classic editor, with a title, slug and content for each language
* A language switcher as a block, a shortcode, `[multilify_switcher]`, or a template tag
* Category, tag, author and date archives under each language prefix, with translatable term names, excerpts and a site title for each language
* No outbound requests, no account and no pro tier

= Learn more =

* [How it works](https://multilify.com/)
* [Documentation](https://multilify.com/en/docs): addresses, the switcher and the filters
* [Moving over from WPML or Polylang](https://multilify.com/en/migrate)
* [Questions and answers](https://multilify.com/en/faq)
* [Release notes](https://multilify.com/en/releases)

== Installation ==

1. Install Multilify from Plugins > Add New and activate it
2. Open Multilify in the admin menu and add your languages. A new install starts with the one your site is set to
3. If your posts are written in another language, make that one the default, with Make default in its row's menu
4. Translate a post in its Translations box
5. Put `[multilify_switcher]` where the language switcher should appear

The [documentation](https://multilify.com/en/docs) covers the rest.

== Frequently Asked Questions ==

= Is it free? =

Yes. There is no pro version and nothing to sign up for.

= Does it work with page builders? =

Multilify translates content that passes through `the_content`, which covers the block editor and the classic editor. Builders that render from their own stored data, such as Elementor, are not translated.

= Where can I find more answers? =

On [multilify.com](https://multilify.com/en/faq): addresses, search engines, caching, WooCommerce, multisite and more. For anything else, open a topic in the [support forum](https://wordpress.org/support/plugin/multilify/).

== Screenshots ==

1. The Languages screen: every language with its address and how much of the site it already covers
2. Adding a language: pick one from the list or search for it, and the code, name and flag fill in
3. The Translations box in the editor: a tab for each language with its own title, slug and content
4. The language switcher on a published post

== Changelog ==

= 1.10.2 =
Fixes
* A language added outside the Languages screen, by WP-CLI, an importer or another plugin, answered 404 at every address under its prefix until the permalinks were saved again. The plugin now renews its address rules whenever the list of languages changes, whoever changed it
* A request with a very long path, as a crawler or an attack sends, kept the server busy for seconds. The lookup behind it is bounded now
* A translation kept a block's custom CSS when its author may not write CSS, which WordPress removes from the post itself. The content of a translation now passes the same check
* A rewrite rule of a theme or another plugin with `lang=` in its query could be dropped when the rewrite rules were rebuilt, and its address then answered 404. The plugin now removes only the rules it registered itself
* Restoring a revision as a user who may not post unfiltered HTML filtered every translation of the entry, also in languages that revision does not hold, so an administrator's markup there was lost. Only the translations the revision brings back are filtered now

= 1.10.1 =
Fixes
* Where the language pack from WordPress.org holds only some of the plugin's texts, the others appeared in English, about half of them on a Spanish site. The translations that come with the plugin now fill the gaps

= 1.10.0 =
Changes
* A new install starts with one language, the site's own, as the default. It started with English and Turkish, so the pages of a German site were marked as English until somebody changed the default
* With one language, the editor no longer shows an empty Translations box. It appears with the second language, and an entry that already holds text in it keeps the box
* Make default is refused, with the reason, while something of your own lives under the current default's code. That language would get a prefix there and hide it

Fixes
* An address that opens with the default language's code and leads to something of your own, such as a page at `/en/about/` on an English site or the permalink structure `/en/%postname%/`, was redirected to one that does not exist
* Adding a language took over addresses of your own that begin with its code, such as a post type at `/fr/`. That code is refused now, with the reason
* With two packs of the site's language installed, such as German and formal German, WordPress printed its own words from the wrong one
* The language switcher had no styles on a site with one language
* On WordPress 7.2, a slug that was already taken and got a number logged a deprecation notice

= 1.9.0 =
New
* A Language Switcher block for the block editor, the Site Editor and widget areas, with options for flags and names
* Category, tag, author and date archives now have an address under each language prefix, and the links the site prints to them carry it
* Term names and descriptions can be translated on the term screens
* Excerpts can be translated, with a Copy original button in the Translations box
* On WordPress 6.4 and newer, revisions keep and restore the translations
* A site title and tagline for each language
* A setting on the Languages screen for the browser language redirect at the site root
* A Site Health test for plain permalinks and a suggested text for the privacy policy
* Yoast SEO, Rank Math, SEOPress, All in One SEO, Slim SEO and The SEO Framework: canonical addresses, titles, descriptions and breadcrumbs of a translated page follow its language, and the language sitemaps stay available where the plugin allows
* Page caches no longer store the redirect at the site root, and WooCommerce's shop under a language prefix is the product archive, with translated product names in its structured data and cart

Fixes
* Translated titles and content lost backslashes and percent signs such as `%50`, and an administrator's iframe or script was removed from a translation
* A page number, `<!--more-->` and `<!--nextpage-->` in a translation are respected, and a comment posted on a translated page returns to it
* The posts page has pages of its own in each language, and reserved words, language codes and addresses of other entries can no longer be taken as a translated slug
* An address a translation used to have now redirects to its current one
* Links, canonicals and redirects follow the permalink structure, including a missing trailing slash and a front such as `/blog/`
* The browser language redirect no longer drops the query string or answers POST requests
* Cached routes no longer outlive a rename, a post type change, a deactivation or an uninstall
* A language name with a quotation mark broke the visual editors on the edit screen
* Navigation links, the Page List block, language sitemaps, the language home and the document title of a translated front page follow the language being viewed
* The language homes and the right-to-left languages declare their direction and alternates correctly
* Keyboard and screen reader fixes on the Languages screen

= 1.8.2 =
Fixes
* Canceling the delete confirmation on the Languages screen left keyboard focus at the top of the page. It now returns to the row's More actions button
* In the post editor, pressing Escape removed the `inert` attribute from the admin page, which could reactivate the page behind another plugin's open dialog

= 1.8.1 =
Fixes
* The translation editors could open empty and take no typing when the block editor moved the Translations box while they were still starting. They are now rebuilt with their content, as they already were when the move came after they had started

= 1.8.0 =
Admin
* The Languages screen is redesigned: each language with its address and progress, an Add language button beside the title, and Make default and Delete in a menu on each row
* Adding a language opens a dialog that lists 32 languages to pick from or search, by their own name or the English one, and fills in the code, name and flag
* Editing a language opens a dialog with the same fields, and its Save button stays off until something changes
* A flag can belong to one language only
* The editor shows one Translations box with a tab for each language, in place of a box per language
* The guide to addresses, the switcher and search engines moved to its own tab, How translating works

Earlier versions are listed in the [release notes](https://multilify.com/en/releases).

== Upgrade Notice ==

= 1.10.2 =
Fixes languages added outside the Languages screen answering 404, slow answers to very long addresses, lost rewrite rules of themes and other plugins, and block CSS kept in a translation. Nothing to do after updating.

= 1.10.1 =
Completes the plugin's own screens where the language pack from WordPress.org is only half translated, as in Spanish. Nothing to do after updating.

= 1.10.0 =
A new install starts with your site's own language instead of English and Turkish. Pages kept under the default language's own code stay where they are. Existing sites keep their languages, and there is nothing to do after updating.

= 1.9.0 =
Adds a language switcher block, archives under each language prefix, translatable excerpts and terms, and fixes for addresses, slugs, canonicals and caching. Nothing to do after updating.

= 1.8.2 =
Fixes keyboard focus after canceling a delete and an Escape key side effect in the editor. Coming from 1.7: 1.8.0 redesigned the Languages screen and moved translations into one tabbed box. Nothing to do after updating.
