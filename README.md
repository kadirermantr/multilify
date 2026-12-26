# Multilify

[![Version](https://img.shields.io/wordpress/plugin/v/multilify.svg?color=blue)](https://wordpress.org/plugins/multilify/)
[![WordPress](https://img.shields.io/wordpress/plugin/wp-version/multilify.svg?color=brightgreen)](https://wordpress.org/plugins/multilify/)
[![Tested](https://img.shields.io/wordpress/plugin/tested/multilify.svg?color=brightgreen)](https://wordpress.org/plugins/multilify/)
![PHP](https://img.shields.io/badge/php-7.4%2B-purple.svg)
![License](https://img.shields.io/badge/license-GPL--2.0-orange.svg)

Multilify is a free WordPress plugin for a site in more than one language: you write each translation inside the original post, and it gets an address of its own, such as `example.com/de/hallo/`.

![The Translations box in the post editor](.github/assets/editor.webp)

```bash
wp plugin install multilify --activate
```

Or with Composer:

```bash
composer config repositories.wp-packages composer https://repo.wp-packages.org
composer require wp-plugin/multilify
```

**Documentation:** https://multilify.com/en/docs

## What It Does

- A Translations box on every post and page, with a title, slug and content for each language, and an excerpt where the post type has one, in the block editor and the classic editor
- A language switcher as a block, the shortcode `[multilify_switcher]` or the template tag `multilify_switcher()`
- hreflang tags with `x-default` for the languages an entry has text in, a sitemap for each added language, and a `lang` attribute and `Content-Language` header that follow the address
- Category, tag, author and date archives and feeds under each language prefix, with translatable names and descriptions for terms, and a site title and tagline for each language
- A Languages column in the post lists, and a count of translated entries for each language on the settings screen
- Translated text and addresses passed on to Yoast SEO, Rank Math, SEOPress, All in One SEO, Slim SEO and The SEO Framework
- A redirect at the site root to the visitor's browser language, on by default once there are two languages. A checkbox on the Languages screen turns it off
- No requests to other servers from the plugin's code, no account and no paid version

## What It Does Not Do

- **Machine translation.** You write each translation, or [your own AI agent does](https://multilify.com/en/agents).
- **Keeping translations up to date.** Each one is its own copy of the content, layout included. When the original changes, you change the translations, and the plugin does not point out the difference.
- **Drafts per language.** On a published post, a translation is public as soon as you save.
- **Typed menu labels, custom links in a menu, widgets, theme strings, custom fields, image alt text and term slugs.** Menu items that point to a post, page or term do follow the language.
- **Page builders that keep their own data**, such as Elementor. Multilify translates what passes through `the_content`.
- **WooCommerce attributes and variation options.** Product names, slugs and long descriptions work once `product` is added through `multilify_post_types`.
- **Regional codes and domains.** A language code is two to five lowercase letters, so `pt-br` does not fit, and every language is a prefix on the same domain.
- **Import and export.** Deleting the plugin deletes the translations. Deactivating it keeps them.
- **REST.** `/wp-json/` answers in the default language, and translations are not in its responses.

## How It Works

A translation is not a second post. Its title, slug, content and excerpt are post meta on the original post, under keys such as `_multilang_title_de`, and `post_content` is never changed. Rewrite rules send `/de/{slug}/` back to that post, and the default language keeps WordPress's own addresses without a prefix.

Under a prefix, a post or custom post type has its slug alone: `/blog/hello/` becomes `/de/hallo/`. A nested page keeps its parents. Two entries of different types that share a slug would share that address, so give at least one of them a translated slug.

## Filters

| Filter | What it changes |
| --- | --- |
| `multilify_post_types` | Post types that get the Translations box. Default: `post` and `page` |
| `multilify_translated_title` | A translated title before it is shown |
| `multilify_translated_content` | Translated content before it is shown |
| `multilify_locale` | The WordPress locale a language switches to. Default: the installed one that matches its code |
| `multilify_is_rtl` | Whether a language is written from right to left |
| `multilify_archive_path` | The path of an archive after the language prefix |
| `multilify_enable_browser_detection` | Whether the site root redirects by browser language. Default: the setting on the Languages screen |
| `multilify_is_crawler` | Which user agents that redirect leaves alone |
| `multilify_flag_choices` | The flags offered in the picker |

For example, to translate WooCommerce products:

```php
add_filter( 'multilify_post_types', function ( $types ) {
	$types[] = 'product';

	return $types;
} );
```

## Contributing

Bug reports and ideas go to [Issues](https://github.com/kadirermantr/multilify/issues). For code, start with [CONTRIBUTING.md](CONTRIBUTING.md).

## Sponsors

Multilify is free and has no paid tier, so development runs on evenings and weekends. If the plugin saves you the cost of a commercial license, [sponsoring the project](https://github.com/sponsors/kadirermantr) helps keep it maintained.

Sponsors at $25 a month and above are listed here.

<!-- sponsors -->
<!-- No sponsors yet. -->
<!-- /sponsors -->
