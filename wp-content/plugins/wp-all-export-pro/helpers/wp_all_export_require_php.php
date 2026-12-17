<?php

if ( ! function_exists('wp_all_export_require_php')) {

	function wp_all_export_require_php() {
		\Wpae\App\Service\PhpGate::requireAllowed();
	}
}
