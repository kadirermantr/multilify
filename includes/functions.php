<?php
/**
 * Functions for themes and other plugins.
 *
 * @package Multilify
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * List the configured languages, in the order the switcher shows them.
 *
 * @since 1.11.0
 *
 * @return array[] Languages, each with code, name, flag and default (bool).
 */
function multilify_get_languages() {
	return multilify()->get_language_list();
}

/**
 * Get the language being served.
 *
 * @since 1.11.0
 *
 * @return string Language code.
 */
function multilify_get_current_language() {
	return multilify()->get_current_language();
}

/**
 * Get one field of an entry's stored translation.
 *
 * @since 1.11.0
 *
 * @param int    $post_id Entry.
 * @param string $field   Field name: title, content, excerpt or slug.
 * @param string $lang    Optional. Language code. Default the language being served.
 * @return string Stored value, unescaped, or an empty string when there is none.
 */
function multilify_get_translation( $post_id, $field, $lang = '' ) {
	return multilify()->get_translation( $post_id, $field, '' === $lang ? multilify()->get_current_language() : $lang );
}

/**
 * Get the address of an entry, or of the page being served, in a language.
 *
 * Without an entry, call it from the wp action on, once WordPress knows which
 * page is being served. That page is the same entry or archive in the
 * language. A page with no counterpart there, such as a search or the second
 * page of the blog, gets the language's home.
 *
 * @since 1.11.0
 *
 * @param string $lang    Language code.
 * @param int    $post_id Optional. Entry. Default 0, the page being served.
 * @return string Absolute URL, unescaped.
 */
function multilify_get_language_url( $lang, $post_id = 0 ) {
	return $post_id ? multilify()->get_language_url( $lang, $post_id ) : multilify()->get_served_language_url( $lang );
}

/**
 * Store an entry's translation into one language.
 *
 * Makes no permission check: the caller decides who may write.
 *
 * @since 1.11.0
 *
 * @param int    $post_id Entry of a translated type.
 * @param string $lang    Code of a configured language.
 * @param array  $fields  Any of title, content, excerpt and slug, as raw, unslashed strings. A blank one removes that part of the translation.
 * @return array|WP_Error What is stored now for each field given, or the reason nothing was written. A field WordPress did not store gives the error not_saved, with the fields under failed in its data.
 */
function multilify_set_translation( $post_id, $lang, array $fields ) {
	return multilify()->set_translation( $post_id, $lang, $fields );
}
