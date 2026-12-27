=== Multilify: Multilingual Translation Without Duplicate Posts ===
Contributors: kadirerman
Tags: multilingual, translation, translate, language switcher, hreflang
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.11.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Make your site multilingual. You write each translation in the original post, it gets its own address, and your current addresses stay as they are.

== Description ==

Multilify lets you publish a WordPress site in more than one language: you write the translation inside the post you already have, and visitors read it at an address of its own.

It is free. There is no paid version and no account to open.

You write each translation yourself, or your own AI agent does. The plugin does not machine-translate, and it does not send your text anywhere.

The addresses you have now stay as they are. A new language adds addresses beside them:

* `example.com/hello/` is the original
* `example.com/de/hallo/` and `example.com/es/hola/` are the same post in German and Spanish

It does not translate menu labels you typed yourself, widgets, your theme's own texts, or pages made with a builder such as Elementor. The full list is under "What It Does Not Do" below.

= Writing a Translation =

* A Translations box on every post and page, in the block editor and the classic editor, with a tab for each language
* A title, slug and content for each language, and an excerpt on posts. Leave the title or the content empty and the original shows in its place
* A Copy original button that fills a tab with the original text. Text built from blocks opens in the Code tab, so its layout is kept
* A Languages column in the Posts and Pages lists that marks which languages each entry has, and a count for each language on the Languages screen
* Names and descriptions of categories, tags and other public taxonomies, and a site title and tagline for each language
* On WordPress 6.4 and newer, revisions keep and restore the title, content and excerpt of each translation
* Unlimited languages, each with a code of two to five lowercase letters, such as `de` or `tr`. A regional code such as `pt-br` does not fit
* Posts and pages from the start, and any other post type after one line of code, the `multilify_post_types` filter
* On a multisite network, each site has its own list of languages

= What Visitors Get =

* A language switcher as a block, a shortcode, `[multilify_switcher]`, or a template tag. On a post it leads to the same post in the other language
* Menu items that point to a post, page, category or tag lead to the translated address, and show the translated name if you kept the original one as the label
* Category, tag, author and date archives, and feeds, under each language's address
* A search that also finds the translated titles and content
* Comments shared by all languages of a post. Someone who comments on a translated page returns to that page
* Dates and WordPress's own texts in the language of the page, once that language is installed in WordPress. Arabic, Hebrew and other right-to-left languages switch the direction of the page

= What Search Engines Get =

* hreflang tags, with x-default, for the languages a post has text in
* A sitemap for each added language, in WordPress's own sitemap index
* A canonical address that points to the original while a post has no translation
* A redirect from the old address when you change the slug of a published translation in the box
* Translated text and addresses passed on to Yoast SEO, Rank Math, SEOPress, All in One SEO, Slim SEO and The SEO Framework

= WooCommerce Products =

A product stays one product in every language, so its price, stock, SKU and orders are shared. You translate its name, slug and long description, after adding products to Multilify with one line of code. The questions below have the line, and what stays untranslated.

= For Developers and AI Agents =

* WP-CLI commands: `wp multilify status` shows how much is translated, `wp multilify language` lists, adds, changes and removes languages, and `wp multilify translation` reads and stores a translation
* On WordPress 6.9 and newer, abilities in the Abilities API that list the languages, read and store a translation, and count what is translated
* Functions for themes and other plugins, such as `multilify_get_translation()` and `multilify_get_language_url()`, an action that fires when a translation is saved, and ten filters

= What It Does Not Do =

* Translate for you. There is no machine translation in it
* Keep a translation up to date. Each one is its own copy of the content, layout included, so a change to the original has to be made in the translations too. The plugin does not point out the difference
* Hold a translation back as a draft. On a published post, a translation is public as soon as you save
* Translate typed menu labels, custom links in a menu, widgets, theme texts, custom fields, image alt text, or the slugs of categories and tags
* Translate pages made with a builder that keeps its own data, such as Elementor
* Use regional codes such as `pt-br`, or a separate domain for each language
* Import from another multilingual plugin, or export translations to a file

= Learn More =

* [Documentation](https://multilify.com/en/docs): addresses, the switcher, the commands and the filters
* [Moving from Polylang, WPML or TranslatePress](https://multilify.com/en/migrate)
* [Translating with an AI agent](https://multilify.com/en/agents)
* [More questions and answers](https://multilify.com/en/faq)
* [Source code on GitHub](https://github.com/kadirermantr/multilify)

== Installation ==

1. Install Multilify from Plugins > Add New and activate it
2. Open Multilify in the admin menu and add a language. The list starts with the one your site is set to
3. If your posts are written in another language, add it and choose Make default in the menu of its row
4. Open a post and fill in its Translations box, below the content. If you do not see the box in the block editor, open the strip named Meta Boxes at the foot of the screen
5. Save, then open the translation at its own address, such as `example.com/de/hallo/`
6. Add the Language Switcher block, or `[multilify_switcher]`, where visitors should change language

Language addresses need a permalink structure other than Plain, under Settings > Permalinks. Site Health tells you when that is missing.

== Frequently Asked Questions ==

= Is it really free? =

Yes. There is no paid version, no account, no word limit and no limit on the number of languages. A slug for each language and the switcher block are included.

= Does it translate for me? =

No. You type or paste each translation into its box. An AI agent of your own can write them too, through the plugin's WP-CLI commands or, on WordPress 6.9 and newer, its abilities, and [this guide](https://multilify.com/en/agents) tells the agent how. Your text then goes to the agent you chose, not to Multilify.

= Will it change my URLs? =

No. The default language keeps the addresses it has, and every other language gets its own prefix, such as `/de/`. After the prefix, a post or product has its slug alone: `/blog/hello/` becomes `/de/hallo/`. A nested page keeps its parent pages in the address.

= Will visitors be redirected by the language of their browser? =

Only if you turn it on. Tick the checkbox under First visit on the Languages screen, and a visitor who opens your home page goes to the language of their browser, or to the one they last picked in the switcher. Logged-in users and search engine crawlers are not redirected. A site that ran the plugin before 1.11.0 keeps the setting it had, which was on unless you had turned it off.

= What does a visitor see when a post is not translated yet? =

The original text, at that language's address. Search engines are pointed to the original, and the language is left out of the hreflang tags and the sitemap. You can translate a site a few posts at a time.

= What happens if I deactivate or delete it? =

Deactivate it and your original posts stay as you wrote them. The language addresses stop working, the translations stay in the database, and `[multilify_switcher]` shows as plain text where you used it. Deleting the plugin also deletes every translation, unless you first tick Keep the languages and translations in the database on the Languages screen. With that on, installing the plugin again brings them back. On a multisite network each site has this setting for itself. There is no export to a file yet.

= Does it work with WooCommerce? =

For product names, slugs and long descriptions, yes. Add this to a code snippets plugin or your child theme's `functions.php`, and products get the Translations box:

`add_filter( 'multilify_post_types', function ( $types ) { $types[] = 'product'; return $types; } );`

Price, stock, SKU and orders are shared by all languages. Attributes and variation options are not translated, and WooCommerce's own product page shows the short description in the original language.

= Does it work with my page builder? =

With the block editor and the classic editor, yes. Builders that show a page from their own stored data, such as Elementor, are not translated. Multilify translates what passes through WordPress's `the_content` filter, so if your builder skips it, the page stays in the original language.

= Does it work with my SEO plugin? =

It works with Yoast SEO, Rank Math, SEOPress, All in One SEO, Slim SEO and The SEO Framework. They receive the translated text and addresses for the tags and sitemaps they build, and how much follows differs from one plugin to the next. A title or description you typed into the SEO plugin's own fields is not translated.

= Can I move from Polylang or WPML? =

Yes, but by hand or with a script of your own, because there is no importer. Both keep each translation as a separate post, so you copy its text into the Translations box of the original. Try it on a copy of your site, and read [the migration guide](https://multilify.com/en/migrate) before you start: a prefix such as `/pt-br/` cannot be kept.

= Does it send anything to another server? =

The plugin makes no requests to other servers, and visitors get one cookie of your own site when they pick a language in the switcher. The switcher's flags are emoji. WordPress itself loads emoji images from s.w.org in browsers that cannot draw them, and you can turn the flags off in the block or with `[multilify_switcher show_flag="false"]`.

= What does it add to my database? =

No new tables. Each translation is up to four rows of post meta on the original post: title, slug, content and excerpt. Old slugs are kept so that they can redirect, and revisions keep copies of the text. Translated category and tag names, a few settings and one index on the post meta table complete the list.

= Where can I ask something else? =

In the [support forum](https://wordpress.org/support/plugin/multilify/). For a bug, an [issue on GitHub](https://github.com/kadirermantr/multilify/issues) works too.

== Screenshots ==

1. A translated post as visitors see it, here in German, with the language switcher under the text
2. The Translations box in the post editor: a tab for each language, with its own title, slug and content, and a link to the translation's own address
3. The Languages screen: each language with its address and how many posts and pages are translated
4. Adding a language: pick one from the list or search for it, and the code, name and flag fill in

== Changelog ==

= 1.11.0 =
New
* WP-CLI commands: `wp multilify status` shows how much of the site is translated into each language, `wp multilify language` lists, adds, changes and removes languages, and `wp multilify translation` reads and stores the translation of a post or page. A language added this way answers at once, without a rewrite flush
* On WordPress 6.9 and newer, four abilities in the Abilities API, for AI agents and other tools: `multilify/list-languages`, `multilify/get-translation`, `multilify/set-translation` and `multilify/get-translation-status`. Each asks for the capability the editor asks for
* Functions for themes and other plugins: `multilify_get_languages()`, `multilify_get_current_language()`, `multilify_get_translation()`, `multilify_get_language_url()` and `multilify_set_translation()`, with the action `multilify_translation_saved` and the filter `multilify_language_url`
* A setting on the Languages screen that keeps the languages and translations in the database when the plugin is deleted
* The Translations box shows the address of each language's version under its slug field, as a link once that version can be opened
* After you add a language, the notice names its address and leads to a page you can translate
* The Languages screen says when the site uses plain permalinks, under which no language address works, and which languages WordPress has no files for yet

Changes
* A new install no longer sends first-time visitors of the home page to the language of their browser. The checkbox under First visit turns it on. A site that already runs the plugin keeps the setting it has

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

= 1.11.0 =
Adds WP-CLI commands, abilities for AI agents and functions for themes, a setting that keeps your translations when the plugin is deleted, and clearer first steps on the Languages screen. New installs start with the browser redirect off. Nothing to do after updating.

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
