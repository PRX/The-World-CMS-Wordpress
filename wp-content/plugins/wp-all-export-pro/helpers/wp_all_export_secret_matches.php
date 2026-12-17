<?php
if ( ! function_exists('wp_all_export_secret_matches')) {

	function wp_all_export_secret_matches($expected, $given) {

		if ( ! is_string($expected) || $expected === '' || ! is_string($given) || $given === '') {
			return false;
		}

		return hash_equals($expected, $given);
	}
}
